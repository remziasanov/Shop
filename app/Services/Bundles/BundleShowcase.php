<?php

declare(strict_types=1);

namespace App\Services\Bundles;

use App\Enums\PriceSource;
use App\Enums\StorefrontSection;
use App\Models\Product;
use App\Models\ProductImage;
use App\Services\Access\ViewerContext;
use App\Services\Catalog\CategoryTree;
use App\Services\Pricing\PriceBook;
use App\Services\Pricing\ViewerPrices;
use App\Settings\SalesSettings;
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
        private readonly SalesSettings $sales,
        private readonly BundleFeatures $features,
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
            // BN-61: a choosable row counts at the viewer's cheapest allowed variant.
            $price = $part->product === null || ! $this->isOpen($part->product) ? null : $this->cheapest($part, $book)[0];

            if ($price === null) {
                return null;
            }

            $sum += $price * $part->qty;
        }

        return $parts === [] ? null : $sum;
    }

    /**
     * @param  list<BundlePart>  $parts
     * @param  int|null  $price  the viewer's price of the bundle, kopecks
     * @return array{rows: list<array{name: string, qty: int, price: string|null, url: string|null, image: array{src: string, alt: string}|null, choice?: array{product: int, name: string, caption: string, options: list<array{id: int, label: string, available: bool}>, selected: int|null}}>, separately: string|null, benefit: string|null, percent: int|null}
     */
    public function view(Product $bundle, array $parts, ?int $price, ?PriceBook $book): array
    {
        $rows = [];
        $sum = $this->sum($bundle, $parts, $book);
        $access = $this->viewer->access();
        $priced = $access->showsPrices() && ! $bundle->price_on_request;

        $varies = false;

        foreach ($parts as $part) {
            $product = $part->product;

            if ($product === null || (! $part->isOpen() && $part->unit() === null)) {
                continue;
            }

            [$each, $spread] = $priced ? $this->cheapest($part, $book) : [null, false];

            // BN-08: a link only to a card this viewer can open.
            $linkable = $this->isOpen($product);
            $image = $product->relationLoaded('mainImage') ? $product->mainImage : null;

            $shown = ! $linkable || $each === null ? null : Money::format($each);
            $varies = $varies || $spread;
            $row = [
                'name' => $part->name(),
                'qty' => $part->qty,
                // BN-08, NF-143: of a card closed to the viewer only the name and the quantity are told.
                'price' => $shown === null || ! $spread ? $shown : __('bundles.choice.from', ['sum' => $shown]),
                'url' => $linkable ? route('product.show', array_filter(['slug' => $product->slug, 'variant' => $part->variantId])) : null,
                'image' => $linkable && $image instanceof ProductImage ? ['src' => $image->urlSmall(), 'alt' => $image->alt ?: $product->name] : null,
            ];

            // NF-161: a card closed to the viewer shows no list of its variants.
            if ($part->isOpen() && $linkable) {
                $row['choice'] = $this->choice($part);
            }

            $rows[] = $row;
        }

        $amount = fn (int $kopecks): string => $varies ? __('bundles.choice.from', ['sum' => Money::format($kopecks)]) : Money::format($kopecks);

        // CP-04: a bundle sold at a contract price shows no struck sum and no benefit.
        $contract = $price !== null && $this->prices->for($bundle, $this->viewer->group(), $book)->source === PriceSource::Contract;
        $benefit = $sum !== null && $price !== null && ! $contract && $sum > $price && $access->allowsSection(StorefrontSection::Promotions) ? $sum - $price : null;

        return [
            'rows' => $rows,
            'separately' => $benefit === null ? null : $amount((int) $sum),
            'benefit' => $benefit === null ? null : $amount($benefit),
            'percent' => $benefit === null ? null : (int) round($benefit * 100 / (int) $sum),
        ];
    }

    /**
     * The viewer's price of one piece (of a choosable row: its cheapest allowed variant, and whether they differ).
     *
     * @return array{int|null, bool}
     */
    private function cheapest(BundlePart $part, ?PriceBook $book): array
    {
        $prices = [];

        foreach ($part->isOpen() ? $part->options : [$part] as $option) {
            $unit = $option->unit();

            if ($unit !== null) {
                $prices[] = $this->prices->for($unit, $this->viewer->group(), $book)->unit;
            }
        }

        return $prices === [] ? [null, false] : [min($prices), min($prices) !== max($prices)];
    }

    /**
     * BN-62: what the buyer may pick. Only «available or not» leaves the server, never the stock.
     *
     * @return array{product: int, name: string, caption: string, options: list<array{id: int, label: string, available: bool}>, selected: int|null}
     */
    private function choice(BundlePart $part): array
    {
        $limited = $this->sales->stock_tracking && ! $this->sales->allow_backorder;
        $options = [];
        $available = [];

        foreach ($part->options as $option) {
            $free = $option->unit()?->availableQty();
            $can = ! $limited || $free === null || $free >= $part->qty;
            $options[] = ['id' => (int) $option->variantId, 'label' => (string) ($option->label ?? $option->variant?->sku), 'available' => $can];

            if ($can) {
                $available[] = (int) $option->variantId;
            }
        }

        // The only available variant is selected at once; the first one only when the setting says so.
        $selected = count($available) === 1 || ($available !== [] && $this->features->choicePreselect()) ? $available[0] : null;

        return [
            'product' => $part->productId,
            'name' => $part->product->name ?? '',
            'caption' => __('bundles.choice.choose', ['name' => $part->axes ?? $part->product->name ?? '']),
            'options' => $options,
            'selected' => $selected,
        ];
    }

    /** Whether the viewer can open the card of a component. */
    private function isOpen(Product $product): bool
    {
        return $product->is_active && ! $product->trashed() && $this->tree->isVisible($product->category_id)
            && $this->viewer->access()->canSeeProduct($product);
    }
}
