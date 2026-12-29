<?php

declare(strict_types=1);

namespace App\Services\Cart;

use App\Enums\StorefrontSection;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Access\ViewerContext;
use App\Services\Search\SearchNormalizer;
use App\Services\Variants\VariantLabel;

/**
 * QO-02: the hints of the row form: the storefront search with its access rules; a card with variants gives its variants.
 */
final class QuickOrderSuggestions
{
    public const LIMIT = 8;

    public const MIN_LENGTH = 2;

    public function __construct(
        private readonly ViewerContext $viewer,
        private readonly SearchNormalizer $normalizer,
        private readonly VariantLabel $labels,
    ) {}

    /**
     * @return list<array{sku: string, name: string}>
     */
    public function for(string $term): array
    {
        $access = $this->viewer->access();

        if (! $access->allowsSection(StorefrontSection::Search) || ! $access->allowsSection(StorefrontSection::Catalog)
            || mb_strlen($this->normalizer->normalize($term)) < self::MIN_LENGTH) {
            return [];
        }

        $products = Product::query()->storefront()->search($term, synonyms: true)->orderBy('sort_order')->orderByDesc('id')->limit(self::LIMIT)->get();
        $cards = $products->filter(fn (Product $product): bool => $product->has_variants)->modelKeys();
        $variants = $cards === [] ? collect() : ProductVariant::query()->whereIn('product_id', $cards)->where('is_active', true)->orderBy('sort_order')->orderBy('id')->limit(100)->get();
        $labels = $this->labels->forMany($variants);
        $found = [];

        foreach ($products as $product) {
            if (! $product->has_variants) {
                $found[] = ['sku' => $product->sku, 'name' => $product->name];

                continue;
            }

            foreach ($variants->where('product_id', $product->id) as $variant) {
                $found[] = ['sku' => $variant->sku, 'name' => trim($product->name.' '.($labels[$variant->id] ?? ''))];
            }
        }

        return array_slice($found, 0, self::LIMIT);
    }
}
