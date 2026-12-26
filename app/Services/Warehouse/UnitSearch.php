<?php

declare(strict_types=1);

namespace App\Services\Warehouse;

use App\Enums\ProductKind;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Bundles\BundleFeatures;
use App\Services\Variants\VariantLabel;

/**
 * Finding a unit of stock in the admin (SJ-11, RC-03): a product without variants or a variant, by name, article or
 * barcode, switched off ones included, deleted ones not. A card with variants cannot be picked itself. The value of
 * an option is `p:{product id}` or `v:{variant id}`.
 */
final class UnitSearch
{
    private const LIMIT = 30;

    private const BUNDLE_LIMIT = 20;

    public function __construct(private readonly VariantLabel $labels) {}

    /**
     * @param  bool  $forBundle  BN-04, BN-47: possible components only (no bundles, no «Цена по запросу»), 20 at most;
     *                           while the choice works also cards with variants as «c:{id}», the buyer chooses (BN-69)
     * @return array<string, string> key => «ART — Name (variant)»
     */
    public function search(string $term, bool $forBundle = false): array
    {
        $term = trim($term);

        if ($term === '') {
            return [];
        }

        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';
        $options = [];
        $choice = $forBundle && app(BundleFeatures::class)->choiceAllowed();

        $products = Product::query()->when(! $choice, fn ($query) => $query->where('has_variants', false))
            ->where(fn ($query) => $query->whereRaw("name like ? escape '!'", [$like])->orWhereRaw("sku like ? escape '!'", [$like]))
            ->tap(fn ($query) => app(BundleFeatures::class)->excludeBundles($query))
            ->when($forBundle, fn ($query) => $query->where('kind', ProductKind::Simple->value)->where('price_on_request', false))
            ->orderBy('name')->limit(self::LIMIT)->get($choice ? ['id', 'sku', 'name', 'has_variants'] : ['id', 'sku', 'name']);

        foreach ($products as $product) {
            if ($choice && $product->has_variants) {
                $options['c:'.$product->id] = $this->choiceTitle($product);
            } else {
                $options['p:'.$product->id] = $product->sku.' — '.$product->name;
            }
        }

        $variants = ProductVariant::query()
            ->whereHas('product', fn ($query) => $query->whereNull('deleted_at')->when($forBundle, fn ($query) => $query->where('price_on_request', false)))
            ->where(fn ($query) => $query->whereRaw("sku like ? escape '!'", [$like])
                ->orWhereRaw("barcode like ? escape '!'", [$like])
                ->orWhereHas('product', fn ($product) => $product->whereRaw("name like ? escape '!'", [$like])))
            ->with('product')->orderBy('product_id')->orderBy('sort_order')->limit(self::LIMIT)->get();

        $labels = $this->labels->forMany($variants);

        foreach ($variants as $variant) {
            $options['v:'.$variant->id] = $this->variantTitle($variant, $labels[$variant->id] ?? '');
        }

        return array_slice($options, 0, $forBundle ? self::BUNDLE_LIMIT : self::LIMIT, true);
    }

    /**
     * The unit of a key, or null (unknown, deleted, or a card with variants).
     */
    public function find(string $key): Product|ProductVariant|null
    {
        [$kind, $id] = array_pad(explode(':', $key, 2), 2, '');

        if ($kind === 'p') {
            $product = Product::query()->find((int) $id);

            return $product !== null && ! $product->has_variants && ! $product->isBundle() ? $product : null;
        }

        if ($kind === 'v') {
            $variant = ProductVariant::query()->whereHas('product', fn ($query) => $query->whereNull('deleted_at'))->with('product')->find((int) $id);

            return $variant !== null && $variant->stockProduct()->has_variants ? $variant : null;
        }

        return null;
    }

    private function choiceTitle(Product $product): string
    {
        return __('bundles.choice.unit_title', ['name' => $product->sku.' — '.$product->name]);
    }

    public function title(string $key): ?string
    {
        if (str_starts_with($key, 'c:')) {
            $card = Product::query()->find((int) substr($key, 2));

            return $card === null ? null : $this->choiceTitle($card);
        }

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
