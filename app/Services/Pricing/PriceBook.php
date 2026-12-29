<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use App\Models\CustomerGroup;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Tiers, exact prices and denormalized group prices of one customer group for a list of items, loaded in a fixed number
 * of queries (GP-03: no database access in loops). Built by {@see PriceResolver::preload()}.
 */
final class PriceBook
{
    /** @var array<string, array<int, int>> item key => min_qty => price in kopecks, sorted by min_qty */
    private array $tiers = [];

    /** @var array<string, array{price: int, old: int|null}> */
    private array $groupRows = [];

    /** @var array<int, true> */
    private array $products = [];

    /** @var array<string, array<int, int>> item key => min_qty => contract price in kopecks, sorted by min_qty */
    private array $contract = [];

    private ?string $contractName = null;

    private function __construct(public readonly int $groupId, public readonly ?ContractList $contractList) {}

    /**
     * @param  iterable<Priceable>  $items
     */
    public static function load(iterable $items, int $groupId, ?ContractList $contractList = null, bool $groupData = true): self
    {
        $book = new self($groupId, $contractList);
        $productIds = [];

        foreach ($items as $item) {
            $productIds[$item->priceProductId()] = $item->priceProductId();
        }

        $book->products = array_fill_keys(array_keys($productIds), true);

        foreach (array_chunk(array_values($productIds), 500) as $chunk) {
            if ($contractList !== null) {
                $book->loadContract($contractList, $chunk);
            }

            // A group without tiers, exact or discounted prices has nothing to read (GP-08).
            if (! $groupData) {
                continue;
            }

            $tiers = DB::table('product_price_tiers')
                ->where('customer_group_id', $groupId)
                ->whereIn('product_id', $chunk)
                ->orderBy('min_qty')
                ->get(['product_id', 'variant_key', 'min_qty', 'price']);

            foreach ($tiers as $row) {
                $book->tiers[self::key((int) $row->product_id, (int) $row->variant_key)][(int) $row->min_qty] = Money::fromRubles((string) $row->price);
            }

            $rows = DB::table('product_group_prices_final')
                ->where('customer_group_id', $groupId)
                ->whereIn('product_id', $chunk)
                ->get(['product_id', 'variant_key', 'final_price', 'display_old_price']);

            foreach ($rows as $row) {
                $book->groupRows[self::key((int) $row->product_id, (int) $row->variant_key)] = [
                    'price' => Money::fromRubles((string) $row->final_price),
                    'old' => $row->display_old_price !== null ? Money::fromRubles((string) $row->display_old_price) : null,
                ];
            }
        }

        foreach ($book->tiers as $key => $tiers) {
            ksort($tiers);
            $book->tiers[$key] = $tiers;
        }

        foreach ($book->contract as $key => $rows) {
            ksort($rows);
            $book->contract[$key] = $rows;
        }

        return $book;
    }

    /**
     * CP-03, CP-07: the rows of the price list for the products, one query; nothing when the list does not work today.
     *
     * @param  list<int>  $productIds
     */
    private function loadContract(ContractList $list, array $productIds): void
    {
        $query = DB::table('price_list_items')
            ->join('price_lists', 'price_lists.id', '=', 'price_list_items.price_list_id')
            ->where('price_lists.id', $list->id)
            ->whereIn('price_list_items.product_id', $productIds);

        $rows = app(ContractPrices::class)->live($query)
            ->get(['price_list_items.product_id', 'price_list_items.variant_key', 'price_list_items.min_qty', 'price_list_items.price', 'price_lists.name']);

        foreach ($rows as $row) {
            $this->contract[self::key((int) $row->product_id, (int) $row->variant_key)][(int) $row->min_qty] = Money::fromRubles((string) $row->price);
            $this->contractName = (string) $row->name;
        }
    }

    public function covers(Priceable $item, CustomerGroup $group): bool
    {
        return $this->groupId === (int) $group->id && $this->contractList?->id === $group->contractList?->id
            && $this->contractList?->mode === $group->contractList?->mode && isset($this->products[$item->priceProductId()]);
    }

    /**
     * CP-06: the contract rows of an item, min_qty => price in kopecks. A variant with any row of its own uses only those
     * (tiers are not mixed), otherwise the rows of its card.
     *
     * @return array<int, int>
     */
    public function contractRows(Priceable $item): array
    {
        $variant = $item->priceVariantId() ?? 0;
        $own = $this->contract[self::key($item->priceProductId(), $variant)] ?? [];

        return $own !== [] || $variant === 0 ? $own : ($this->contract[self::key($item->priceProductId(), 0)] ?? []);
    }

    public function contractName(): ?string
    {
        return $this->contractName;
    }

    /**
     * min_qty => price (kopecks), ascending; min_qty 1 is the exact group price.
     *
     * @return array<int, int>
     */
    public function tiers(Priceable $item): array
    {
        return $this->tiers[self::key($item->priceProductId(), $item->priceVariantId() ?? 0)] ?? [];
    }

    /**
     * @return array{price: int, old: int|null}|null
     */
    public function groupRow(Priceable $item): ?array
    {
        return $this->groupRows[self::key($item->priceProductId(), $item->priceVariantId() ?? 0)] ?? null;
    }

    private static function key(int $productId, int $variantKey): string
    {
        return $productId.':'.$variantKey;
    }
}
