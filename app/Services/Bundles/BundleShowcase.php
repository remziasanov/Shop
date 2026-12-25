<?php

declare(strict_types=1);

namespace App\Services\Bundles;

use App\Enums\StorefrontSection;
use App\Models\Product;
use App\Models\ProductImage;
use App\Services\Access\ViewerContext;
use App\Services\Catalog\CategoryTree;
use App\Services\Pricing\PriceBook;
use App\Services\Pricing\ViewerPrices;
use App\Support\Money;
use Illuminate\Database\Eloquent\Collection;

/**
 * BN-25, BN-20, BN-08: the «В комплекте» block of a bundle page and the sum «по отдельности». Money at the viewer's
 * prices; nothing about stock, cost or the reason of unavailability leaves the server.
 */
final class BundleShowcase
{
    public function __construct(
        private readonly ViewerPrices $prices,
        private readonly ViewerContext $viewer,
        private readonly CategoryTree $tree,
    ) {}

    /**
     * Loads the photos of the components (one query).
     *
     * @param  list<BundlePart>  $parts
     */
    public function loadImages(array $parts): void
    {
        $products = [];

        foreach ($parts as $part) {
            if ($part->product !== null) {
                $products[$part->product->id] = $part->product;
            }
        }

        (new Collection(array_values($products)))->loadMissing('mainImage');
    }

    /**
     * The viewer's sum of the parts, null when prices are hidden from the group, a part is gone or a part is closed to
     * the viewer: with the other prices in sight the sum would tell the price of the closed one (NF-143).
     *
     * @param  list<BundlePart>  $parts
     */
    public function sum(Product $bundle, array $parts, ?PriceBook $book): ?int
    {
        if (! $this->viewer->access()->showsPrices() || $bundle->price_on_request) {
            return null;
        }

        $sum = 0;

        foreach ($parts as $part) {
            $unit = $part->unit();

            if ($unit === null || $part->product === null || ! $this->isOpen($part->product)) {
                return null;
            }

            $sum += $this->prices->for($unit, $this->viewer->group(), $book)->unit * $part->qty;
        }

        return $parts === [] ? null : $sum;
    }

    /**
     * @param  list<BundlePart>  $parts
     * @param  int|null  $price  the viewer's price of the bundle, kopecks
     * @return array{rows: list<array{name: string, qty: int, price: string|null, url: string|null, image: array{src: string, alt: string}|null}>, separately: string|null, benefit: string|null, percent: int|null}
     */
    public function view(Product $bundle, array $parts, ?int $price, ?PriceBook $book): array
    {
        $rows = [];
        $sum = $this->sum($bundle, $parts, $book);
        $access = $this->viewer->access();
        $priced = $access->showsPrices() && ! $bundle->price_on_request;

        foreach ($parts as $part) {
            $product = $part->product;
            $unit = $part->unit();

            if ($product === null || $unit === null) {
                continue;
            }

            // BN-08: a link only to a card this viewer can open.
            $linkable = $this->isOpen($product);
            $image = $product->relationLoaded('mainImage') ? $product->mainImage : null;

            $rows[] = [
                'name' => $part->name(),
                'qty' => $part->qty,
                // BN-08, NF-143: of a card closed to the viewer only the name and the quantity are told.
                'price' => ! $linkable || ! $priced ? null : Money::format($this->prices->for($unit, $this->viewer->group(), $book)->unit),
                'url' => $linkable ? route('product.show', array_filter(['slug' => $product->slug, 'variant' => $part->variantId])) : null,
                'image' => $linkable && $image instanceof ProductImage ? ['src' => $image->urlSmall(), 'alt' => $image->alt ?: $product->name] : null,
            ];
        }

        $benefit = $sum !== null && $price !== null && $sum > $price && $access->allowsSection(StorefrontSection::Promotions) ? $sum - $price : null;

        return [
            'rows' => $rows,
            'separately' => $benefit === null ? null : Money::format((int) $sum),
            'benefit' => $benefit === null ? null : Money::format($benefit),
            'percent' => $benefit === null ? null : (int) round($benefit * 100 / (int) $sum),
        ];
    }

    /** Whether the viewer can open the card of a component. */
    private function isOpen(Product $product): bool
    {
        return $product->is_active && ! $product->trashed() && $this->tree->isVisible($product->category_id)
            && $this->viewer->access()->canSeeProduct($product);
    }
}
