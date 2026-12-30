<?php

declare(strict_types=1);

namespace App\Services\Integrations\Api;

use App\Enums\ProductKind;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Support\SkuMatch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * API-07, API-08: the units (a product without variants, or a variant) a read route lists: those named by `sku` (up to
 * 100, comma-separated), otherwise keyset pages by the id of the unit, products first, then variants. Deleted products
 * and variants (also variants of deleted cards) are not listed.
 */
final class ApiUnitReader
{
    public const DEFAULT_LIMIT = 100;

    public const MAX_LIMIT = 200;

    public const MAX_SKUS = 100;

    /**
     * @param  bool  $bundles  a bundle has a price but no stock of its own
     * @param  list<string>  $cardColumns  columns of the cards of the variants to load
     * @return array{units: list<Product|ProductVariant>, next_cursor: string|null}
     */
    public function read(Request $request, bool $bundles, array $cardColumns = []): array
    {
        $sku = ApiQuery::string($request, 'sku');

        return $sku === null ? $this->page($request, $bundles, $cardColumns) : ['units' => $this->named($sku, $bundles, $cardColumns), 'next_cursor' => null];
    }

    /**
     * @param  list<string>  $cardColumns
     * @return list<Product|ProductVariant>
     */
    private function named(string $sku, bool $bundles, array $cardColumns): array
    {
        $skus = array_values(array_unique(array_filter(array_map(trim(...), explode(',', $sku)), fn (string $s): bool => $s !== '')));

        if (count($skus) > self::MAX_SKUS) {
            throw ApiException::invalid(['sku' => 'sku_max']);
        }

        $found = [];

        foreach ([SkuMatch::whereIn($this->products($bundles), 'sku', $skus)->get(), SkuMatch::whereIn($this->variants($cardColumns), 'sku', $skus)->get()] as $units) {
            foreach ($units as $unit) {
                $found[mb_strtolower($unit->sku)] = $unit;
            }
        }

        $ordered = [];

        foreach ($skus as $requested) {
            $key = mb_strtolower($requested);

            if (isset($found[$key])) {
                $ordered[$key] = $found[$key];
            }
        }

        return array_values($ordered);
    }

    /**
     * @param  list<string>  $cardColumns
     * @return array{units: list<Product|ProductVariant>, next_cursor: string|null}
     */
    private function page(Request $request, bool $bundles, array $cardColumns): array
    {
        $limit = ApiQuery::limit($request, self::DEFAULT_LIMIT, self::MAX_LIMIT);
        [$kind, $after] = $this->cursor($request);
        $units = [];

        if ($kind === 'p') {
            foreach ($this->products($bundles)->where('id', '>', $after)->orderBy('id')->limit($limit + 1)->get() as $product) {
                $units[] = $product;
            }

            $after = 0;
        }

        if (count($units) <= $limit) {
            foreach ($this->variants($cardColumns)->where('id', '>', $after)->orderBy('id')->limit($limit + 1 - count($units))->get() as $variant) {
                $units[] = $variant;
            }
        }

        $more = count($units) > $limit;
        $units = array_slice($units, 0, $limit);
        $last = $units === [] ? null : $units[count($units) - 1];

        return [
            'units' => $units,
            'next_cursor' => $more && $last !== null ? ApiCursor::encode([$last instanceof ProductVariant ? 'v' : 'p', $last->id]) : null,
        ];
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function cursor(Request $request): array
    {
        $value = ApiQuery::string($request, 'cursor');

        if ($value === null) {
            return ['p', 0];
        }

        $parts = ApiCursor::decode($value, 2);

        if ($parts === null || ! in_array($parts[0], ['p', 'v'], true) || preg_match('/\A\d{1,18}\z/', $parts[1]) !== 1) {
            throw ApiException::invalid(['cursor' => 'cursor']);
        }

        return [$parts[0], (int) $parts[1]];
    }

    /**
     * @return Builder<Product>
     */
    private function products(bool $bundles): Builder
    {
        return Product::query()->where('has_variants', false)->when(! $bundles, fn ($query) => $query->where('kind', '!=', ProductKind::Bundle->value));
    }

    /**
     * @param  list<string>  $cardColumns
     * @return Builder<ProductVariant>
     */
    private function variants(array $cardColumns): Builder
    {
        return ProductVariant::query()
            // The default scope leaves out deleted cards; the relation of a variant does not.
            ->whereIn('product_id', Product::query()->select('id'))
            ->when($cardColumns !== [], fn ($query) => $query->with('product:'.implode(',', ['id', ...$cardColumns])));
    }
}
