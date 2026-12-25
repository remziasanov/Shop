<?php

declare(strict_types=1);

namespace App\Services\Warehouse;

use App\Enums\AuditAction;
use App\Enums\StockDocumentType;
use App\Enums\StocktakeStatus;
use App\Enums\StocktakeUncounted;
use App\Jobs\PostStocktakeChunk;
use App\Models\Stocktake;
use App\Models\StocktakeItem;
use App\Models\User;
use App\Services\Stock\StockContext;
use App\Services\Stock\StockDelta;
use App\Services\Stock\StockService;
use App\Services\Users\AuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Posting a stocktake by difference (IV-09, IV-10, D-278): `counted − (book + in orders)` is added to the current
 * stock, so sales made since the snapshot stay. Up to 300 lines with a difference are posted in the request in one
 * transaction, more go to the queue in batches of 200, each in its own transaction. `posted_at` of a line, set in the
 * same transaction, makes a repeated run harmless.
 */
final class StocktakePoster
{
    public const REQUEST_LIMIT = 300;

    public const BATCH = 200;

    public function __construct(
        private readonly StockService $stock,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * The lines posting still has to write: counted (or «uncounted as zero») with a difference.
     *
     * @return Builder<StocktakeItem>
     */
    public function pending(Stocktake $stocktake): Builder
    {
        $zero = $stocktake->uncounted === StocktakeUncounted::Zero;

        return StocktakeItem::query()
            ->where('stocktake_id', $stocktake->id)
            ->whereNull('posted_at')
            ->whereNotNull('book_qty')
            ->tap(StocktakeReport::whereNotBlocked(...))
            ->where(function (Builder $query) use ($zero): void {
                $query->where(fn (Builder $counted) => $counted->whereNotNull('counted_qty')->whereRaw('counted_qty <> book_qty + in_orders_qty'));

                if ($zero) {
                    $query->orWhere(fn (Builder $uncounted) => $uncounted->whereNull('counted_qty')->whereRaw('book_qty + in_orders_qty <> 0'));
                }
            });
    }

    /**
     * Start posting. The right and the switch are checked by {@see StocktakeService::post()}.
     *
     * @throws StocktakeException
     */
    public function start(int $stocktakeId, User $user): Stocktake
    {
        $stocktake = DB::transaction(function () use ($stocktakeId, $user): Stocktake {
            $stocktake = Stocktake::query()->lockForUpdate()->findOrFail($stocktakeId);

            if ($stocktake->status !== StocktakeStatus::Draft) {
                throw StocktakeException::because('not_draft');
            }

            $total = $this->pending($stocktake)->count();
            $stocktake->posted_by_user_id = $user->id;
            $stocktake->progress_cursor = 0;
            $stocktake->progress_done = 0;
            $stocktake->progress_total = $total;
            $stocktake->progress_at = now();
            $stocktake->error = null;

            if ($total <= self::REQUEST_LIMIT) {
                $this->batch($stocktake, $this->pending($stocktake)->orderBy('id')->get(), $user);
                $this->finish($stocktake, $user);
            } else {
                $stocktake->status = StocktakeStatus::Posting;
                $stocktake->save();
            }

            return $stocktake;
        }, 3);

        if ($stocktake->status === StocktakeStatus::Posting) {
            PostStocktakeChunk::dispatch($stocktake->id);
        }

        return $stocktake;
    }

    /**
     * Post batches until the deadline. True when the document is posted (or there is nothing to do).
     */
    public function step(int $stocktakeId, ?float $deadline = null): bool
    {
        do {
            $done = DB::transaction(function () use ($stocktakeId): bool {
                // The first statement is the lock: two runners cannot take the same lines.
                $stocktake = Stocktake::query()->lockForUpdate()->find($stocktakeId);

                if ($stocktake === null || $stocktake->status !== StocktakeStatus::Posting) {
                    return true;
                }

                $user = User::query()->find($stocktake->posted_by_user_id);
                $lines = $this->pending($stocktake)->orderBy('id')->limit(self::BATCH)->get();

                if ($lines->isNotEmpty()) {
                    $this->batch($stocktake, $lines, $user);
                    $stocktake->progress_at = now();
                    $stocktake->error = null;
                    $stocktake->save();

                    if ($lines->count() === self::BATCH) {
                        return false;
                    }
                }

                $this->finish($stocktake, $user);

                return true;
            }, 3);

            if ($done) {
                return true;
            }
        } while ($deadline === null || microtime(true) < $deadline);

        return false;
    }

    /**
     * @param  Collection<int, StocktakeItem>  $items
     */
    private function batch(Stocktake $stocktake, Collection $items, ?User $user): void
    {
        $lines = [];
        $ids = [];
        $labels = [];
        $gone = [];

        foreach ($items as $item) {
            // A deleted product, or a variant removed since the snapshot (its id is nulled, the label stays): the
            // difference belongs to nothing and must not reach the card.
            if ($item->product_id === null || ($item->variant_id === null && $item->variant_label !== null)) {
                $gone[] = $item->id;

                continue;
            }

            $lines[] = new StockDelta($item->product_id, $item->variant_id, (int) $item->counted_qty - (int) $item->book_qty - $item->in_orders_qty);
            $ids[] = $item->id;

            if ($item->variant_id !== null) {
                $labels[$item->variant_id] = (string) $item->variant_label;
            }
        }

        $groups = $gone === [] ? [] : [0 => $gone];

        if ($lines !== []) {
            $context = ($user === null ? new StockContext : StockContext::by($user))
                ->withDocument(StockDocumentType::Stocktake, $stocktake->id, $stocktake->number)
                ->withVariantLabels($labels);

            foreach ($this->stock->applyDeltas($lines, $context) as $index => $applied) {
                $groups[$applied->applied][] = $ids[$index];
            }
        }

        $now = now();

        foreach ($groups as $delta => $group) {
            StocktakeItem::query()->whereKey($group)->toBase()->update(['posted_delta' => $delta, 'posted_at' => $now]);
        }

        $stocktake->progress_done += $items->count();
        $stocktake->lines_posted += $items->count();
    }

    private function finish(Stocktake $stocktake, ?User $user): void
    {
        $stocktake->status = StocktakeStatus::Posted;
        $stocktake->posted_at = now();
        $stocktake->progress_at = now();
        $stocktake->save();

        $totals = DB::table('stocktake_items')->where('stocktake_id', $stocktake->id)
            ->selectRaw('coalesce(sum(case when posted_delta > 0 then posted_delta else 0 end), 0) as surplus, coalesce(sum(case when posted_delta < 0 then -posted_delta else 0 end), 0) as shortage')
            ->first();

        $this->audit->record(AuditAction::StocktakePosted, $user, $stocktake, [
            'number' => $stocktake->number,
            'lines' => $stocktake->lines_posted,
            'surplus' => (int) ($totals->surplus ?? 0),
            'shortage' => (int) ($totals->shortage ?? 0),
        ]);
    }
}
