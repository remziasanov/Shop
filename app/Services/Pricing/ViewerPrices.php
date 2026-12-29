<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use App\Enums\ContractPriceMode;
use App\Enums\PriceSource;
use App\Models\CustomerGroup;
use App\Services\Catalog\CatalogVersion;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Display prices of the storefront for a customer group (GP-09, GP-10): wraps {@see PriceResolver} so that lists, the
 * product page and the variant picker share one rule and one batch load ({@see PriceResolver::preload()}).
 */
final class ViewerPrices
{
    public function __construct(private readonly PriceResolver $resolver) {}

    /**
     * Whether the group has any tiers or exact/discounted prices at all. A group without them pays the retail price
     * everywhere (GP-08), so lists skip the price queries for it. The flag comes with the viewer's group row (no query);
     * a group loaded otherwise is asked once per catalog version (every change of group prices moves it on, 26.3).
     */
    public function hasData(CustomerGroup $group): bool
    {
        // CP-05: a buyer with a price list has prices of their own whatever the group holds.
        if ($group->contractList !== null) {
            return true;
        }

        if (! $group->exists) {
            return false;
        }

        // The viewer's group row carries the flag (CustomerGroup::scopeWithPriceData): no query at all.
        $flag = $group->hasPriceDataFlag();

        if ($flag !== null) {
            return $flag;
        }

        return Cache::remember('group-prices:'.$group->id.':'.CatalogVersion::current(), 600, fn (): bool => (bool) DB::scalar(
            'select (exists (select 1 from product_group_prices_final where customer_group_id = ?) or exists (select 1 from product_price_tiers where customer_group_id = ?))',
            [$group->id, $group->id],
        ));
    }

    /**
     * Load the data of all items of a page at once; null for a group without any price data (nothing to load).
     *
     * @param  iterable<Priceable>  $items
     */
    public function preload(iterable $items, CustomerGroup $group): ?PriceBook
    {
        return $this->hasData($group) ? $this->resolver->preload($items, $group) : null;
    }

    /**
     * The viewer's price of an item at quantity 1. Without a book a group with price data loads the item's own data; a
     * group without any pays the retail price (no queries).
     */
    public function for(Priceable $item, CustomerGroup $group, ?PriceBook $book = null): ViewerPrice
    {
        if ($book === null && ! $this->hasData($group)) {
            return new ViewerPrice($item->retailPriceKopecks(), PriceSource::Retail, $item->retailOldPriceKopecks(), null, []);
        }

        $resolved = $this->resolver->resolve($item, $group, 1, $book);
        $book ??= $this->resolver->preload([$item], $group);

        return new ViewerPrice($resolved->unitPrice, $resolved->source, $resolved->oldPrice, $resolved->retailStrikePrice($group), $this->tiersOf($item, $group, $book, $resolved->unitPrice));
    }

    /**
     * The quantity tiers of the viewer: those of the group, or, for a unit of a price list, the quantities at which the
     * unit price changes ({@see PriceResolver}).
     *
     * @return list<array{min: int, price: int}>
     */
    private function tiersOf(Priceable $item, CustomerGroup $group, PriceBook $book, int $unit): array
    {
        $contract = $book->contractRows($item);
        $breaks = [...array_keys($book->tiers($item)), ...array_keys($contract)];
        sort($breaks);
        $tiers = [];
        $last = $unit;

        foreach (array_unique($breaks) as $minQty) {
            if ($minQty < 2) {
                continue;
            }

            $price = $contract === [] ? $book->tiers($item)[$minQty] : $this->resolver->resolve($item, $group, $minQty, $book)->unitPrice;

            if ($contract === [] || $price !== $last) {
                $tiers[] = ['min' => $minQty, 'price' => $price];
                $last = $price;
            }
        }

        return $tiers;
    }

    /**
     * Lowest and highest price of the active variants of cards for the group, one query (VR-08, GP-06): a variant
     * without own group price counts with its retail price.
     *
     * @param  list<int>  $productIds
     * @param  PriceBook|null  $book  the page's prices: the variants of a price list viewer are priced from it (CP-05)
     * @return array<int, array{min: int, max: int, contract?: bool}>
     */
    public function variantRanges(array $productIds, CustomerGroup $group, ?PriceBook $book = null): array
    {
        if ($productIds === []) {
            return [];
        }

        $contract = $book !== null && $group->contractList !== null;
        $rows = DB::table('product_variants as v')
            ->leftJoin('product_group_prices_final as pg', function ($join) use ($group): void {
                $join->on('pg.product_id', '=', 'v.product_id')
                    ->on('pg.variant_key', '=', 'v.id')
                    ->where('pg.customer_group_id', '=', (int) $group->id);
            })
            ->whereIn('v.product_id', $productIds)
            ->where('v.is_active', true)
            ->whereNull('v.deleted_at')
            ->when(! $contract, fn ($query) => $query->groupBy('v.product_id')
                ->selectRaw('v.product_id, MIN(COALESCE(pg.final_price, v.final_price)) as lo, MAX(COALESCE(pg.final_price, v.final_price)) as hi'))
            ->when($contract, fn ($query) => $query->select(['v.id', 'v.product_id'])->selectRaw('COALESCE(pg.final_price, v.final_price) as lo'))
            ->get();

        if ($contract) {
            return $this->contractRanges($rows, $group, $book);
        }

        $ranges = [];

        foreach ($rows as $row) {
            $ranges[(int) $row->product_id] = ['min' => Money::fromRubles((string) $row->lo), 'max' => Money::fromRubles((string) $row->hi)];
        }

        return $ranges;
    }

    /**
     * CP-05: the ranges of a price list viewer: every variant at quantity 1, the list row winning (or the lower one of
     * the two in the «best» mode). `contract` tells that the lowest price is a contract one.
     *
     * @param  Collection<int, \stdClass>  $rows
     * @return array<int, array{min: int, max: int, contract: bool}>
     */
    private function contractRanges(Collection $rows, CustomerGroup $group, PriceBook $book): array
    {
        $ranges = [];

        foreach ($rows as $row) {
            $unit = new ListUnit((int) $row->product_id, (int) $row->id);
            $ordinary = Money::fromRubles((string) $row->lo);
            $rows1 = $book->contractRows($unit);
            $price = $ordinary;
            $contract = false;

            if (isset($rows1[1]) && ! ($group->contractList?->mode === ContractPriceMode::Best && $ordinary < $rows1[1])) {
                $price = $rows1[1];
                $contract = true;
            }

            $range = $ranges[(int) $row->product_id] ?? null;

            if ($range === null || $price < $range['min']) {
                $ranges[(int) $row->product_id] = ['min' => $price, 'max' => max($price, $range['max'] ?? $price), 'contract' => $contract];
            } else {
                $ranges[(int) $row->product_id]['max'] = max($range['max'], $price);
            }
        }

        return $ranges;
    }
}
