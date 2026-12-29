<?php

declare(strict_types=1);

namespace App\Services\Cart;

use App\Enums\QuickOrderUploadStatus;
use App\Exceptions\QuickOrderFileException;
use App\Jobs\ProcessQuickOrderFile;
use App\Models\Cart;
use App\Models\QuickOrderUpload;
use App\Services\Access\ViewerContext;
use App\Settings\B2bSettings;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * QO-03: files of more than {@see SYNC_ROWS} rows, read by the queue {@see STEP_ROWS} rows a step. The record keeps the
 * typed articles and quantities only; prices and visibility are decided when the customer looks at the result.
 *
 * @phpstan-import-type Row from QuickOrderParser
 */
final class QuickOrderUploads
{
    public const SYNC_ROWS = 200;

    public const STEP_ROWS = 200;

    public const STEP_SECONDS = 20;

    public const KEEP_HOURS = 24;

    public const DIRECTORY = 'quick-order';

    /** A processing that has not moved for this long is taken as lost and does not block the next file. */
    public const STALE_MINUTES = 15;

    public function __construct(
        private readonly QuickOrderFile $files,
        private readonly QuickOrderParser $parser,
        private readonly CartService $carts,
        private readonly ViewerContext $viewer,
        private readonly B2bSettings $settings,
    ) {}

    /**
     * Takes an uploaded file: a small one is read at once, a large one is queued.
     *
     * @return array{rows: list<Row>, upload: null}|array{rows: null, upload: QuickOrderUpload}
     *
     * @throws QuickOrderFileException
     */
    public function accept(string $path, Request $request): array
    {
        $this->files->assertSafe($path);

        $limit = $this->settings->quick_order_file_rows;
        $rows = [];

        foreach ($this->files->rows($path) as $row) {
            if (count($rows) >= $limit) {
                throw new QuickOrderFileException(__('b2b.quick.errors.too_many_file_rows', ['count' => $limit]));
            }

            $rows[] = $row;
        }

        if ($rows === []) {
            throw new QuickOrderFileException(__('b2b.quick.errors.file_empty'));
        }

        if (count($rows) <= self::SYNC_ROWS) {
            return ['rows' => $this->parser->merge($rows), 'upload' => null];
        }

        return ['rows' => null, 'upload' => $this->queue($path, count($rows), $request)];
    }

    /**
     * The upload of the visitor, null when it is not theirs or gone.
     */
    public function find(int $id, Request $request): ?QuickOrderUpload
    {
        $customer = $this->viewer->customer();
        $cart = $customer === null ? $this->carts->current($request) : null;

        if ($customer === null && $cart === null) {
            return null;
        }

        return $this->owned($customer?->id, $cart?->id)->whereKey($id)->first();
    }

    /**
     * One step of the queue: the next rows of the file. The last step deletes the file.
     *
     * @return bool true when rows are left
     */
    public function process(int $id): bool
    {
        $upload = QuickOrderUpload::query()->find($id);

        if ($upload === null || ! in_array($upload->status, [QuickOrderUploadStatus::Pending, QuickOrderUploadStatus::Processing], true)) {
            return false;
        }

        $deadline = microtime(true) + self::STEP_SECONDS;
        $rows = $upload->result['rows'] ?? [];
        $position = 0;
        $taken = 0;

        foreach ($this->files->rows($this->disk()->path($upload->path)) as $row) {
            if ($position++ < $upload->rows_done) {
                continue;
            }

            $rows[] = [$row['sku'], $row['qty'], $row['bad']];

            if (++$taken >= self::STEP_ROWS || microtime(true) >= $deadline) {
                break;
            }
        }

        $done = $upload->rows_done + $taken;
        $finished = $taken === 0 || $done >= $upload->rows_total;
        $upload->forceFill([
            'rows_done' => $done,
            'result' => ['rows' => $rows],
            'status' => $finished ? QuickOrderUploadStatus::Done : QuickOrderUploadStatus::Processing,
        ])->save();

        if ($finished) {
            $this->disk()->delete($upload->path);
        }

        return ! $finished;
    }

    public function fail(int $id): void
    {
        $upload = QuickOrderUpload::query()->find($id);

        if ($upload !== null) {
            $this->disk()->delete($upload->path);
            $upload->forceFill(['status' => QuickOrderUploadStatus::Failed])->save();
        }
    }

    /**
     * The rows of a finished upload, repeats added up.
     *
     * @return list<Row>
     */
    public function rowsOf(QuickOrderUpload $upload): array
    {
        $rows = [];

        foreach ($upload->result['rows'] ?? [] as [$sku, $qty, $bad]) {
            $rows[] = $this->parser->row((string) $sku, $qty === null ? null : (int) $qty, (bool) $bad);
        }

        return $this->parser->merge($rows);
    }

    /**
     * `shop:cleanup`: records after 24 hours and files left without one; no query while the function was never on.
     */
    public function purge(float $deadline): int
    {
        if (! $this->settings->quick_order_seen) {
            return 0;
        }

        $purged = 0;
        $before = now()->subHours(self::KEEP_HOURS);

        do {
            $uploads = QuickOrderUpload::query()->where('created_at', '<', $before)->orderBy('id')->limit(200)->get(['id', 'path']);

            foreach ($uploads as $upload) {
                $this->disk()->delete($upload->path);
            }

            $purged += $uploads->isEmpty() ? 0 : QuickOrderUpload::query()->whereKey($uploads->modelKeys())->delete();
        } while ($uploads->count() === 200 && microtime(true) < $deadline);

        // The record of a deleted account or cart is gone by the cascade; its file is not.
        foreach ($this->disk()->files(self::DIRECTORY) as $file) {
            if (microtime(true) >= $deadline) {
                break;
            }

            if ($this->disk()->lastModified($file) < $before->getTimestamp()) {
                $this->disk()->delete($file);
            }
        }

        return $purged;
    }

    /**
     * QO-03: one processing per customer at a time.
     */
    private function queue(string $path, int $total, Request $request): QuickOrderUpload
    {
        $customer = $this->viewer->customer();
        $cart = $customer === null ? $this->carts->getOrCreate($request) : null;
        $busy = __('b2b.quick.errors.busy');

        try {
            return Cache::lock('quick-order-upload:'.($customer !== null ? 'c'.$customer->id : 'g'.($cart->id ?? 0)), 30)->block(3, function () use ($path, $total, $customer, $cart, $busy): QuickOrderUpload {
                $active = $this->owned($customer?->id, $cart?->id)
                    ->whereIn('status', [QuickOrderUploadStatus::Pending->value, QuickOrderUploadStatus::Processing->value])
                    ->where('updated_at', '>=', now()->subMinutes(self::STALE_MINUTES))
                    ->exists();

                if ($active) {
                    throw new QuickOrderFileException($busy);
                }

                return $this->store($path, $total, $customer?->id, $cart);
            });
        } catch (LockTimeoutException) {
            throw new QuickOrderFileException($busy);
        }
    }

    private function store(string $path, int $total, ?int $customerId, ?Cart $cart): QuickOrderUpload
    {
        // QO-06: the name of the customer's file is never part of a path.
        $stored = self::DIRECTORY.'/'.Str::uuid().'.upload';
        $stream = fopen($path, 'rb');

        if ($stream === false || ! $this->disk()->put($stored, $stream)) {
            throw new QuickOrderFileException(__('b2b.quick.errors.file_rejected'));
        }

        if (is_resource($stream)) {
            fclose($stream);
        }

        try {
            $upload = QuickOrderUpload::query()->create([
                'customer_id' => $customerId,
                'cart_id' => $cart?->id,
                'path' => $stored,
                'status' => QuickOrderUploadStatus::Pending,
                'rows_total' => $total,
            ]);
            ProcessQuickOrderFile::dispatch($upload->id);
        } catch (Throwable $e) {
            $this->disk()->delete($stored);

            throw $e;
        }

        return $upload;
    }

    /**
     * @return Builder<QuickOrderUpload>
     */
    private function owned(?int $customerId, ?int $cartId): Builder
    {
        return $customerId !== null
            ? QuickOrderUpload::query()->where('customer_id', $customerId)
            : QuickOrderUpload::query()->whereNull('customer_id')->where('cart_id', $cartId);
    }

    private function disk(): Filesystem
    {
        return Storage::disk('local');
    }
}
