<?php

declare(strict_types=1);

namespace App\Services\B2b\PriceLists;

use App\Enums\AuditAction;
use App\Enums\PriceChangeSource;
use App\Exceptions\ExchangeFileException;
use App\Jobs\ImportPriceListItems;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\User;
use App\Services\Import\ImportReader;
use App\Services\Integrations\Api\ApiSkuIndex;
use App\Services\Integrations\Exchange\ExchangeFileInspector;
use App\Services\Pricing\PriceChangeContext;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * CP-08: rows of a price list from a file («Артикул», «Цена», «От количества»), in queued steps of 500 rows of at most
 * 25 seconds. «upsert» adds and updates; «replace» also removes every row that the file does not name. The result, with
 * the articles that were not found, comes as a panel notification.
 */
final class PriceListImporter
{
    public const DISK = 'local';

    public const DIRECTORY = 'price-lists';

    public const BATCH = 500;

    public const MAX_FILE_ROWS = 5000;

    public const LISTED = 30;

    public const MAX_UNPACKED_BYTES = 20 * 1024 * 1024;

    public const MODE_UPSERT = 'upsert';

    public const MODE_REPLACE = 'replace';

    public function __construct(
        private readonly PermissionService $permissions,
        private readonly AuditLogger $audit,
        private readonly PriceListRows $rows,
        private readonly PriceChangeContext $context,
        private readonly ImportReader $reader,
        private readonly ApiSkuIndex $index,
        private readonly ExchangeFileInspector $inspector,
    ) {}

    /**
     * Checks the header of the stored file and queues the import.
     */
    public function start(User $actor, PriceList $list, string $path, string $mode): void
    {
        $this->authorize($actor);

        if (! in_array($mode, [self::MODE_UPSERT, self::MODE_REPLACE], true)) {
            $this->fail('mode', __('integrations.errors.value'));
        }

        $disk = Storage::disk(self::DISK);

        // NF-177: the archive is checked before anything reads it.
        try {
            $this->inspector->assertTable($disk->path($path), self::MAX_UNPACKED_BYTES);
        } catch (ExchangeFileException) {
            $disk->delete($path);
            $this->fail('file', __('b2b.price_lists.import.errors.rejected'));
        }

        $columns = $this->columns($this->reader->headers($disk->path($path)));

        if (! isset($columns['sku'], $columns['price'])) {
            $disk->delete($path);
            $this->fail('file', __('b2b.price_lists.import.errors.columns'));
        }

        ImportPriceListItems::dispatch($list->id, $actor->id, $path, $mode, ['cursor' => 0, 'started' => now()->toDateTimeString(), 'changed' => 0, 'unchanged' => 0, 'errors' => 0, 'missing' => [], 'missing_count' => 0, 'limit' => false]);
    }

    /**
     * One step; returns the state of the next one, or null when the import is over.
     *
     * @param  array{cursor: int, started: string, changed: int, unchanged: int, errors: int, missing: list<string>, missing_count: int, limit: bool}  $state
     * @return array{cursor: int, started: string, changed: int, unchanged: int, errors: int, missing: list<string>, missing_count: int, limit: bool}|null
     */
    public function step(int $priceListId, int $userId, string $path, string $mode, array $state, float $deadline): ?array
    {
        $disk = Storage::disk(self::DISK);
        $actor = User::query()->find($userId);

        if ($actor === null || ! $this->permissions->allows($actor, 'price_lists.manage') || ! $disk->exists($path)) {
            $disk->delete($path);

            return null;
        }

        while (microtime(true) < $deadline) {
            [$batch, $more] = $this->read($disk->path($path), $state['cursor']);

            if ($state['cursor'] + count($batch) > self::MAX_FILE_ROWS) {
                $disk->delete($path);
                $this->notify($actor, __('b2b.price_lists.import.errors.too_many_rows', ['max' => self::MAX_FILE_ROWS]), '', false);

                return null;
            }

            if ($batch !== [] && ! $this->apply($priceListId, $actor, $batch, $mode, $state)) {
                $disk->delete($path);

                return null;
            }

            $state['cursor'] += count($batch);

            if (! $more) {
                $this->finish($priceListId, $actor, $path, $mode, $state);

                return null;
            }
        }

        return $state;
    }

    /**
     * The next batch of data rows as cells of the three columns.
     *
     * @return array{0: list<array{sku: string, price: string, qty: string}>, 1: bool} the rows and whether more follow
     */
    private function read(string $path, int $skip): array
    {
        $columns = null;
        $rows = [];
        $seen = 0;

        foreach ($this->reader->open($path) as $cells) {
            if ($columns === null) {
                $columns = $this->columns($cells);

                continue;
            }

            if ($seen++ < $skip) {
                continue;
            }

            if (count($rows) >= self::BATCH) {
                return [$rows, true];
            }

            $rows[] = [
                'sku' => trim((string) ($cells[$columns['sku'] ?? -1] ?? '')),
                'price' => trim((string) ($cells[$columns['price'] ?? -1] ?? '')),
                'qty' => trim((string) ($cells[$columns['qty'] ?? -1] ?? '')),
            ];
        }

        return [$rows, false];
    }

    /**
     * @param  list<string|null>  $header
     * @return array{sku?: int, price?: int, qty?: int}
     */
    private function columns(array $header): array
    {
        $found = [];

        foreach ($header as $i => $title) {
            $title = mb_strtolower(trim((string) $title));

            foreach (['sku', 'price', 'qty'] as $key) {
                if ($title === mb_strtolower(__('b2b.price_lists.columns.'.$key))) {
                    $found[$key] ??= $i;
                }
            }
        }

        return $found;
    }

    /**
     * @param  list<array{sku: string, price: string, qty: string}>  $batch
     * @param  array{cursor: int, started: string, changed: int, unchanged: int, errors: int, missing: list<string>, missing_count: int, limit: bool}  $state
     */
    private function apply(int $priceListId, User $actor, array $batch, string $mode, array &$state): bool
    {
        $units = $this->index->find(array_values(array_filter(array_column($batch, 'sku'), fn (string $sku): bool => $sku !== '' && mb_strlen($sku) <= 100)));

        $written = null;
        $write = function (PriceList $list) use ($batch, $units, $mode, &$state): bool {
            $changed = false;

            foreach ($batch as $row) {
                $unit = $units[mb_strtolower($row['sku'])] ?? null;

                if ($unit === null) {
                    if ($row['sku'] !== '' || $row['price'] !== '') {
                        $state['missing_count']++;

                        if (count($state['missing']) < self::LISTED) {
                            $state['missing'][] = mb_substr($row['sku'], 0, 100);
                        }
                    }

                    continue;
                }

                $qty = $row['qty'] === '' ? 1 : (ctype_digit($row['qty']) ? (int) $row['qty'] : 0);
                $price = PriceListService::kopecks($row['price']);

                if ($qty < 1 || $qty > PriceListRows::MAX_QTY || $price === null) {
                    $state['errors']++;

                    // «Replace» must not delete the row of a line that could not be read.
                    if ($mode === self::MODE_REPLACE) {
                        PriceListItem::query()->where('price_list_id', $list->id)->where('product_id', $unit['product'])
                            ->where('variant_key', $unit['variant'] ?? 0)->toBase()->update(['updated_at' => now()]);
                    }

                    continue;
                }

                $result = $this->rows->put($list, $unit['product'], $unit['variant'], $qty, $price, $mode === self::MODE_REPLACE);

                if ($result === 'ok') {
                    $state['changed']++;
                    $changed = true;
                } elseif ($result === 'unchanged') {
                    $state['unchanged']++;
                } else {
                    $state['limit'] = true;
                }
            }

            return $changed;
        };
        $this->context->run(PriceChangeSource::Import, null, function () use ($priceListId, $write, &$written): void {
            $written = $this->rows->within($priceListId, $write);
        }, $actor->id);

        return $written !== null;
    }

    /**
     * @param  array{cursor: int, started: string, changed: int, unchanged: int, errors: int, missing: list<string>, missing_count: int, limit: bool}  $state
     */
    private function finish(int $priceListId, User $actor, string $path, string $mode, array $state): void
    {
        $removed = 0;

        if ($mode === self::MODE_REPLACE && ! $state['limit']) {
            $this->context->run(PriceChangeSource::Import, null, function () use ($priceListId, $state, &$removed): void {
                $this->rows->within($priceListId, function (PriceList $list) use ($state, &$removed): bool {
                    PriceListItem::query()->where('price_list_id', $list->id)->where('updated_at', '<', $state['started'])
                        ->chunkById(self::BATCH, function ($items) use ($list, &$removed): void {
                            foreach ($items as $item) {
                                $this->rows->remove($list, $item);
                                $removed++;
                            }
                        });

                    return $removed > 0;
                });
            }, $actor->id);
        }

        Storage::disk(self::DISK)->delete($path);
        $list = PriceList::query()->find($priceListId);

        if ($list !== null) {
            $this->audit->record(AuditAction::PriceListImported, $actor, $list, ['name' => $list->name, 'changed' => $state['changed'], 'removed' => $removed]);
        }

        $body = __('b2b.price_lists.import.result', ['changed' => $state['changed'], 'unchanged' => $state['unchanged'], 'removed' => $removed, 'errors' => $state['errors'], 'missing' => $state['missing_count']]);

        if ($state['missing'] !== []) {
            $rest = $state['missing_count'] - count($state['missing']);
            $body .= ' '.__('b2b.price_lists.import.missing', ['list' => implode(', ', $state['missing'])]).($rest > 0 ? ' '.__('b2b.price_lists.import.missing_rest', ['count' => $rest]) : '');
        }

        if ($state['limit']) {
            $body .= ' '.__('b2b.price_lists.errors.rows_limit', ['limit' => PriceListRows::MAX_ROWS]);
        }

        $this->notify($actor, __('b2b.price_lists.import.done', ['name' => $list->name ?? '']), e($body), ! $state['limit']);
    }

    /** The state of the job is lost after its retries: the file is removed and the author is told. */
    public function abort(int $userId, string $path, string $reason): void
    {
        Storage::disk(self::DISK)->delete($path);
        $actor = User::query()->find($userId);

        if ($actor !== null) {
            $this->notify($actor, __('b2b.price_lists.import.failed'), e(mb_substr($reason, 0, 500)), false);
        }
    }

    private function notify(User $actor, string $title, string $body, bool $success): void
    {
        $notification = Notification::make()->title($title)->body($body);
        ($success ? $notification->success() : $notification->warning())->sendToDatabase($actor);
    }

    private function authorize(User $actor): void
    {
        if (! $this->permissions->allows($actor, 'price_lists.manage')) {
            throw new AuthorizationException;
        }
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
