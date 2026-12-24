<?php

declare(strict_types=1);

namespace App\Services\Warehouse;

use App\Enums\StockDocumentType;
use App\Enums\StocktakeScope;
use App\Enums\StocktakeStatus;
use App\Enums\StocktakeUncounted;
use App\Jobs\BuildStocktakeSnapshot;
use App\Models\Stocktake;
use App\Models\StocktakeItem;
use App\Models\User;
use App\Services\Users\PermissionService;
use App\Settings\WarehouseSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The stocktake document (IV-01…IV-12): creation, counting, the file, posting, deletion. Every operation checks the
 * switch (IV-01), the right and, under a lock of the document row, its state. A posted stocktake is never changed
 * again, so there is no cancellation (IV-12).
 */
final class StocktakeService
{
    /** IV-07, IV-10: the queue has not moved the document for this long, the browser may do the work. */
    public const STALLED_SECONDS = 60;

    /** Time of one browser fallback request (IM-10: at most 20 s). */
    public const BROWSER_BUDGET = 15.0;

    public function __construct(
        private readonly StocktakeSnapshot $snapshot,
        private readonly StocktakeFileReader $files,
        private readonly StocktakePoster $poster,
        private readonly StocktakeReport $report,
        private readonly DocumentNumberGenerator $numbers,
        private readonly PermissionService $permissions,
    ) {}

    public function enabled(): bool
    {
        return app(WarehouseSettings::class)->stocktaking_enabled;
    }

    public function may(?User $user, string $ability): bool
    {
        return $this->enabled() && $user !== null && $this->permissions->allows($user, 'stocktakes.'.$ability);
    }

    /**
     * IV-06: a blind count hides the book stock from everyone who may not post, until the stocktake is posted.
     */
    public function mayReadBook(?User $user, Stocktake $stocktake): bool
    {
        return ! $stocktake->hide_book_qty || $stocktake->status === StocktakeStatus::Posted || $this->may($user, 'post');
    }

    public function hasOpen(): bool
    {
        return Stocktake::query()->where('status', '!=', StocktakeStatus::Posted->value)->exists();
    }

    /**
     * Create the document and start its snapshot (IV-02, IV-04).
     *
     * @param  array{scope?: string, category_ids?: list<int|string>|null, include_open_orders?: bool, hide_book_qty?: bool, uncounted?: string, comment?: string|null}  $data
     *
     * @throws StocktakeException|AuthorizationException
     */
    public function create(array $data, User $user): Stocktake
    {
        $this->authorize($user, 'create');

        $scope = StocktakeScope::from($data['scope'] ?? StocktakeScope::All->value);
        $categories = array_values(array_unique(array_map(intval(...), $data['category_ids'] ?? [])));

        if ($scope === StocktakeScope::Categories && $categories === []) {
            throw StocktakeException::because('no_categories');
        }

        $stocktake = DB::transaction(function () use ($data, $scope, $categories, $user): Stocktake {
            // The counter row serialises creation, so two users cannot both find «no open stocktake».
            $number = $this->numbers->next(StockDocumentType::Stocktake);

            if ($this->hasOpen()) {
                throw StocktakeException::because('open_exists');
            }

            $stocktake = new Stocktake;
            $stocktake->fill([
                'scope' => $scope,
                'category_ids' => $scope === StocktakeScope::Categories ? $categories : null,
                'include_open_orders' => (bool) ($data['include_open_orders'] ?? app(WarehouseSettings::class)->stocktaking_include_open_orders),
                'hide_book_qty' => (bool) ($data['hide_book_qty'] ?? false),
                'uncounted' => StocktakeUncounted::from($data['uncounted'] ?? StocktakeUncounted::Skip->value),
                'comment' => ($data['comment'] ?? null) === null ? null : mb_substr((string) $data['comment'], 0, 500),
            ]);
            $stocktake->number = $number;
            $stocktake->created_by_user_id = $user->id;
            $stocktake->snapshot_at = now();

            if ($scope !== StocktakeScope::File) {
                $units = $this->snapshot->countUnits($stocktake);

                if ($units === 0) {
                    throw StocktakeException::because('nothing_to_count');
                }

                $stocktake->status = StocktakeStatus::Loading;
                $stocktake->progress_total = $units;
                $stocktake->progress_at = now();
            }

            $stocktake->save();

            return $stocktake;
        });

        if ($stocktake->status === StocktakeStatus::Loading) {
            if ($stocktake->progress_total <= StocktakeSnapshot::REQUEST_LIMIT) {
                $this->snapshot->step($stocktake->id);
            } else {
                BuildStocktakeSnapshot::dispatch($stocktake->id);
            }
        }

        return $stocktake->refresh();
    }

    /**
     * IV-06: the counted quantity of one line; null = not counted.
     *
     * @throws StocktakeException|AuthorizationException
     */
    public function setCounted(Stocktake $stocktake, int $itemId, ?int $qty, User $user): void
    {
        $this->authorize($user, 'update');

        if ($qty !== null && ($qty < 0 || $qty > StocktakeFileReader::MAX_QTY)) {
            throw StocktakeException::because('quantity', ['max' => StocktakeFileReader::MAX_QTY]);
        }

        DB::transaction(function () use ($stocktake, $itemId, $qty): void {
            $locked = $this->lockDraft($stocktake->id);
            $item = $locked->items()->whereNotNull('book_qty')->lockForUpdate()->findOrFail($itemId);
            $this->write($locked, $item, $qty);
        });
    }

    /**
     * IV-06: the scanner field. Adds one to the line of this article or variant barcode; null when the document has
     * no such line.
     *
     * @throws StocktakeException|AuthorizationException
     */
    public function addByCode(Stocktake $stocktake, string $code, User $user): ?StocktakeItem
    {
        $this->authorize($user, 'update');
        $code = trim($code);

        if ($code === '') {
            return null;
        }

        return DB::transaction(function () use ($stocktake, $code): ?StocktakeItem {
            $locked = $this->lockDraft($stocktake->id);
            $query = $locked->items()->whereNotNull('book_qty');
            // The article first (indexed by the document), then the barcode of a variant.
            $item = (clone $query)->where('sku', $code)->lockForUpdate()->first()
                ?? (clone $query)->whereIn('variant_id', DB::table('product_variants')->select('id')->where('barcode', $code))->lockForUpdate()->first();

            if ($item === null) {
                return null;
            }

            $this->write($locked, $item, min(($item->counted_qty ?? 0) + 1, StocktakeFileReader::MAX_QTY));

            return $item;
        });
    }

    /**
     * IV-04: take the snapshot again: of one line, of the lines whose quantity in unshipped orders has changed
     * (`$ordersChanged`), or else of every line not counted yet. The count of a refreshed line is cleared. Returns the
     * number of lines refreshed; a unit that is gone or untracked keeps its old figures.
     *
     * @throws StocktakeException|AuthorizationException
     */
    public function refreshBook(Stocktake $stocktake, User $user, ?int $itemId = null, bool $ordersChanged = false): int
    {
        $this->authorize($user, 'update');
        $ids = match (true) {
            $itemId !== null => [$itemId],
            $ordersChanged => $this->report->ordersChanged($stocktake->refresh())->orderBy('stocktake_items.id')->pluck('stocktake_items.id')->all(),
            default => null,
        };
        // Only the bulk refresh of uncounted lines must leave a line counted in the meantime alone.
        $uncountedOnly = $ids === null;
        $refreshed = 0;
        $cursor = 0;

        while (true) {
            $items = StocktakeItem::query()
                ->where('stocktake_id', $stocktake->id)
                ->whereNotNull('book_qty')
                ->whereNotNull('product_id')
                ->when($ids !== null, fn ($query) => $query->whereKey($ids), fn ($query) => $query->whereNull('counted_qty'))
                ->where('id', '>', $cursor)
                ->orderBy('id')
                ->limit(StocktakeSnapshot::CHUNK)
                ->get();

            if ($items->isEmpty()) {
                return $refreshed;
            }

            $cursor = (int) $items->last()->id;
            $variantIds = $items->whereNotNull('variant_id')->pluck('variant_id')->all();
            $productIds = $items->whereNull('variant_id')->whereNull('variant_label')->pluck('product_id')->all();
            $parentIds = $this->snapshot->parents($variantIds);

            $refreshed += DB::transaction(function () use ($stocktake, $items, $productIds, $variantIds, $parentIds, $uncountedOnly): int {
                $locked = $this->lockDraft($stocktake->id);
                $rows = [];

                foreach ($this->snapshot->lines($locked, $productIds, $variantIds, $parentIds) as $row) {
                    $rows[$row['variant_id'] !== null ? 'v'.$row['variant_id'] : 'p'.$row['product_id']] = $row;
                }

                $count = 0;

                foreach ($items as $item) {
                    $row = $rows[$item->variant_id !== null ? 'v'.$item->variant_id : 'p'.$item->product_id] ?? null;
                    $query = DB::table('stocktake_items')->where('id', $item->id)
                        ->when($uncountedOnly, fn ($query) => $query->whereNull('counted_qty'));

                    if ($row === null || $query->doesntExist()) {
                        continue;
                    }

                    $query->update(['book_qty' => $row['book_qty'], 'in_orders_qty' => $row['in_orders_qty'], 'journal_mark' => $row['journal_mark'], 'counted_qty' => null]);
                    $count++;
                }

                if (! $uncountedOnly) {
                    $locked->lines_counted = $locked->items()->whereNotNull('book_qty')->whereNotNull('counted_qty')->count();
                    $locked->save();
                }

                return $count;
            }, 3);
        }
    }

    /**
     * IV-07.
     *
     * @throws StocktakeException|AuthorizationException
     */
    public function attachFile(Stocktake $stocktake, string $path, string $originalName, User $user): void
    {
        $this->authorize($user, 'update');
        $this->files->attach($stocktake, $path, $originalName);
    }

    /**
     * IV-09.
     *
     * @throws StocktakeException|AuthorizationException
     */
    public function post(Stocktake $stocktake, User $user): Stocktake
    {
        $this->authorize($user, 'post');

        return $this->poster->start($stocktake->id, $user);
    }

    /**
     * IV-12: only a stocktake that changed no stock can be deleted.
     *
     * @throws StocktakeException|AuthorizationException
     */
    public function delete(Stocktake $stocktake, User $user): void
    {
        $this->authorize($user, 'delete');

        DB::transaction(function () use ($stocktake): void {
            $locked = Stocktake::query()->lockForUpdate()->findOrFail($stocktake->id);

            if (! in_array($locked->status, [StocktakeStatus::Draft, StocktakeStatus::Loading], true)) {
                throw StocktakeException::because('posted');
            }

            $locked->delete();
        });

        Storage::disk(StocktakeFileReader::DISK)->deleteDirectory(StocktakeFileReader::DIRECTORY.'/'.$stocktake->id);
    }

    /**
     * Whether the browser may take over (the queue has not moved the document for a minute).
     */
    public function needsFallback(Stocktake $stocktake): bool
    {
        return in_array($stocktake->status, [StocktakeStatus::Loading, StocktakeStatus::Posting], true)
            && ($stocktake->progress_at === null || $stocktake->progress_at->lte(now()->subSeconds(self::STALLED_SECONDS)));
    }

    /**
     * One step of the background work from the browser. True while there is more to do.
     *
     * @throws AuthorizationException
     */
    public function browserStep(Stocktake $stocktake, User $user, float $budget = self::BROWSER_BUDGET): bool
    {
        $stocktake->refresh();
        $deadline = microtime(true) + $budget;

        if ($stocktake->status === StocktakeStatus::Posting) {
            $this->authorize($user, 'post');

            return ! $this->poster->step($stocktake->id, $deadline);
        }

        if ($stocktake->status !== StocktakeStatus::Loading) {
            return false;
        }

        $this->authorize($user, 'update');

        return $stocktake->file_path === null
            ? ! $this->snapshot->step($stocktake->id, $deadline)
            : ! $this->files->step($stocktake->id, $deadline);
    }

    private function write(Stocktake $locked, StocktakeItem $item, ?int $qty): void
    {
        $change = (int) ($qty !== null) - (int) ($item->counted_qty !== null);

        // A count entered by hand answers whatever the file had wrong with the line.
        DB::table('stocktake_items')->where('id', $item->id)->update(['counted_qty' => $qty, 'issue' => null]);
        $item->counted_qty = $qty;

        if ($change !== 0) {
            $locked->lines_counted += $change;
            $locked->save();
        }
    }

    /**
     * @throws StocktakeException
     */
    private function lockDraft(int $id): Stocktake
    {
        $stocktake = Stocktake::query()->lockForUpdate()->findOrFail($id);

        if ($stocktake->status !== StocktakeStatus::Draft) {
            throw StocktakeException::because('not_draft');
        }

        return $stocktake;
    }

    /**
     * @throws AuthorizationException
     */
    private function authorize(User $user, string $ability): void
    {
        if (! $this->may($user, $ability)) {
            throw new AuthorizationException;
        }
    }
}
