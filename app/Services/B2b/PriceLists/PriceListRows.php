<?php

declare(strict_types=1);

namespace App\Services\B2b\PriceLists;

use App\Models\PriceHistory;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Services\Pricing\PriceChangeContext;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * CP-02, CP-08: the only writer of the rows of price lists (admin, import file, API, auto-import). Every write is made
 * inside {@see within()}: the list is locked, so the limit of rows holds and the version (the key of the storefront
 * caches, CP-05) grows once per changed batch. A change of a price is kept in the price history.
 */
final class PriceListRows
{
    public const MAX_ROWS = 5000;

    public const MAX_QTY = 999999999;

    /** History field of a price list row. */
    public const HISTORY_FIELD = 'contract_price';

    private ?int $count = null;

    public function __construct(private readonly PriceChangeContext $context) {}

    /**
     * Runs the writes of `$callback` for the locked list; the callback returns whether it changed anything. Null when the
     * list is gone.
     *
     * @param  callable(PriceList): bool  $callback
     */
    public function within(int $priceListId, callable $callback): ?bool
    {
        return DB::transaction(function () use ($priceListId, $callback): ?bool {
            $list = PriceList::query()->whereKey($priceListId)->lockForUpdate()->first();

            if ($list === null) {
                return null;
            }

            $this->count = null;
            $changed = $callback($list);

            if ($changed) {
                // Not an edit of the list itself: only the version of the cache key moves.
                DB::table('price_lists')->where('id', $list->id)->update(['version' => DB::raw('version + 1'), 'updated_at' => now()]);
            }

            return $changed;
        }, 3);
    }

    /**
     * Adds or updates one row of the locked list; a null price removes it.
     *
     * @return 'ok'|'unchanged'|'limit'
     */
    public function put(PriceList $list, int $productId, ?int $variantId, int $minQty, ?int $kopecks, bool $touch = false): string
    {
        $key = $variantId ?? 0;
        $row = PriceListItem::query()->where('price_list_id', $list->id)->where('product_id', $productId)
            ->where('variant_key', $key)->where('min_qty', $minQty)->first();

        if ($kopecks === null) {
            if ($row === null) {
                return 'unchanged';
            }

            $this->remove($list, $row);

            return 'ok';
        }

        $old = $row === null ? null : Money::fromRubles($row->price);

        if ($old === $kopecks) {
            if ($touch) {
                $row->touch();
            }

            return 'unchanged';
        }

        if ($row === null) {
            $this->count ??= PriceListItem::query()->where('price_list_id', $list->id)->count();

            if ($this->count >= self::MAX_ROWS) {
                return 'limit';
            }

            $this->count++;
            $row = new PriceListItem(['price_list_id' => $list->id, 'product_id' => $productId, 'variant_id' => $variantId, 'min_qty' => $minQty]);
        }

        $row->price = Money::toRubles($kopecks);
        $row->save();
        $this->history($list, $productId, $variantId, $minQty, $old, $kopecks);

        return 'ok';
    }

    /** Removes a row of the locked list and records it. */
    public function remove(PriceList $list, PriceListItem $row): void
    {
        $this->history($list, $row->product_id, $row->variant_id, $row->min_qty, Money::fromRubles($row->price), null);
        $row->delete();

        if ($this->count !== null) {
            $this->count--;
        }
    }

    private function history(PriceList $list, int $productId, ?int $variantId, int $minQty, ?int $old, ?int $new): void
    {
        PriceHistory::query()->insert([
            'product_id' => $productId,
            'variant_id' => $variantId,
            'field' => self::HISTORY_FIELD,
            'old_value' => $old === null ? null : Money::toRubles($old),
            'new_value' => $new === null ? null : Money::toRubles($new),
            'source' => $this->context->source()->value,
            'user_id' => $this->context->userId(),
            'import_id' => $this->context->importId(),
            'api_token_id' => $this->context->apiTokenId(),
            'price_list_id' => $list->id,
            'min_qty' => $minQty,
            'created_at' => now(),
        ]);
    }
}
