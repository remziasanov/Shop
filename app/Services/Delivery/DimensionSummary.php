<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Models\Product;
use App\Services\Catalog\CategoryTree;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * WD-08: where the weight of the products comes from. Also the query behind the filter «Вес» of the product table.
 */
final class DimensionSummary
{
    public const OWN = 'own';

    public const CATEGORY = 'category';

    public const NONE = 'none';

    public const CACHE_KEY = 'delivery.weight_summary';

    public function __construct(private readonly CategoryTree $tree) {}

    /**
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public function filter(Builder $query, ?string $source): Builder
    {
        return match ($source) {
            self::OWN => $query->whereNotNull('products.weight_g'),
            self::CATEGORY => $query->whereNull('products.weight_g')->whereIn('products.category_id', $this->categoriesWithWeight()),
            self::NONE => $query->whereNull('products.weight_g')->whereNotIn('products.category_id', $this->categoriesWithWeight()),
            default => $query,
        };
    }

    /**
     * @return array{own: int, category: int, none: int} cached for ten minutes
     */
    public function counts(): array
    {
        return Cache::remember(self::CACHE_KEY, 600, fn (): array => [
            self::OWN => $this->filter(Product::query(), self::OWN)->count(),
            self::CATEGORY => $this->filter(Product::query(), self::CATEGORY)->count(),
            self::NONE => $this->filter(Product::query(), self::NONE)->count(),
        ]);
    }

    /**
     * @return list<int> categories whose products get a default weight from them or from above
     */
    private function categoriesWithWeight(): array
    {
        $ids = [];

        foreach (array_keys($this->tree->nodes()) as $id) {
            foreach ($this->tree->selfAndAncestorIds($id) as $ancestor) {
                if ($this->tree->node($ancestor)?->defaultWeightG !== null) {
                    $ids[] = $id;

                    break;
                }
            }
        }

        return $ids;
    }
}
