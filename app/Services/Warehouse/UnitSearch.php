<?php

declare(strict_types=1);

namespace App\Services\Warehouse;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Variants\VariantLabel;

/**
 * Finding a unit of stock in the admin (SJ-11, RC-03): a product without variants or a variant, by name, article or
 * barcode, switched off ones included, deleted ones not. A card with variants cannot be picked itself. The value of
 * an option is `p:{product id}` or `v:{variant id}`.
 */
final class UnitSearch
{
    private const LIMIT = 30;

    public function __construct(private readonly VariantLabel $labels) {}

    /**
     * @return array<string, string> key => «ART — Name (variant)»
     */
    public function search(string $term): array
    {
        $term = trim($term);

        if ($term === '') {
            return [];
        }

        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';
        $options = [];

        $products = Product::query()->where('has_variants', false)
            ->where(fn ($query) => $query->whereRaw("name like ? escape '!'", [$like])->orWhereRaw("sku like ? escape '!'", [$like]))
            ->orderBy('name')->limit(self::LIMIT)->get(['id', 'sku', 'name']);

        foreach ($products as $product) {
            $options['p:'.$product->id] = $product->sku.' — '.$product->name;
        }

        $variants = ProductVariant::query()
            ->whereHas('product', fn ($query) => $query->whereNull('deleted_at'))
            ->where(fn ($query) => $query->whereRaw("sku like ? escape '!'", [$like])
                ->orWhereRaw("barcode like ? escape '!'", [$like])
                ->orWhereHas('product', fn ($product) => $product->whereRaw("name like ? escape '!'", [$like])))
            ->with('product')->orderBy('product_id')->orderBy('sort_order')->limit(self::LIMIT)->get();

        $labels = $this->labels->forMany($variants);

        foreach ($variants as $variant) {
            $options['v:'.$variant->id] = $this->variantTitle($variant, $labels[$variant->id] ?? '');
        }

        return array_slice($options, 0, self::LIMIT, true);
    }

    /**
     * The unit of a key, or null (unknown, deleted, or a card with variants).
     */
    public function find(string $key): Product|ProductVariant|null
    {
        [$kind, $id] = array_pad(explode(':', $key, 2), 2, '');

        if ($kind === 'p') {
            $product = Product::query()->find((int) $id);

            return $product !== null && ! $product->has_variants ? $product : null;
        }

        if ($kind === 'v') {
            $variant = ProductVariant::query()->whereHas('product', fn ($query) => $query->whereNull('deleted_at'))->with('product')->find((int) $id);

            return $variant !== null && $variant->stockProduct()->has_variants ? $variant : null;
        }

        return null;
    }

    public function title(string $key): ?string
    {
        $unit = $this->find($key);

        return match (true) {
            $unit instanceof ProductVariant => $this->variantTitle($unit, $this->labels->for($unit)),
            $unit instanceof Product => $unit->sku.' — '.$unit->name,
            default => null,
        };
    }

    private function variantTitle(ProductVariant $variant, string $label): string
    {
        return $variant->sku.' — '.$variant->stockProduct()->name.($label === '' ? '' : ' ('.$label.')');
    }
}
