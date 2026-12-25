<?php

declare(strict_types=1);

namespace App\Observers;

use App\Enums\PriceChangeSource;
use App\Exceptions\BundleException;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Bundles\BundleAggregator;
use App\Services\Bundles\BundleGuard;
use App\Services\Catalog\RedirectService;
use App\Services\Catalog\SlugService;
use App\Services\Media\ImageProcessor;
use App\Services\Pricing\GroupPriceRecalculator;
use App\Services\Pricing\PriceChangeContext;
use App\Services\Pricing\PriceHistoryRecorder;
use App\Services\Pricing\ProductPriceUpdater;
use App\Services\Search\SearchNormalizer;
use App\Services\Variants\SkuGuard;
use App\Services\Variants\VariantAggregator;
use Illuminate\Support\Facades\DB;

/**
 * Thin glue: slug, redirects, search text, price columns, price history and photo files.
 */
final class ProductObserver
{
    public function __construct(
        private readonly SlugService $slugs,
        private readonly RedirectService $redirects,
        private readonly SearchNormalizer $search,
        private readonly ProductPriceUpdater $prices,
        private readonly PriceHistoryRecorder $history,
        private readonly ImageProcessor $images,
        private readonly SkuGuard $skus,
        private readonly VariantAggregator $aggregator,
        private readonly GroupPriceRecalculator $groupPrices,
        private readonly PriceChangeContext $context,
    ) {}

    /** BN-14: changes of a component that move the availability, the reason or the price of its bundles. */
    private const COMPONENT_FIELDS = ['final_price', 'is_active', 'price_on_request', 'age_restriction', 'category_id', 'has_variants', 'cost_price', 'deleted_at'];

    public function saving(Product $product): void
    {
        // BN-02: the type is chosen once; a bundle has no variants and is never «price on request».
        if ($product->exists && $product->isDirty('kind')) {
            throw BundleException::of('kind_locked');
        }

        if ($product->isBundle() && ($product->has_variants || $product->price_on_request)) {
            throw BundleException::of($product->has_variants ? 'no_variants' : 'no_price_on_request');
        }

        if (! $product->exists || $product->isDirty('slug') || trim((string) $product->slug) === '') {
            $product->slug = $this->slugs->resolve('products', $product->slug, (string) $product->name, $product->id);
        }

        if (! $product->exists || $product->isDirty(['name', 'sku', 'brand']) || $product->search_text === '') {
            $product->search_text = $this->search->buildSearchText((string) $product->name, (string) $product->sku, (string) $product->brand);
        }

        // VR-04: an article is unique among products and variants (the unique index covers products only).
        if (! $product->exists || $product->isDirty('sku')) {
            $this->skus->assertAvailable((string) $product->sku, $product);
        }

        // A card with variants takes its prices from them (see saved()).
        if (! $this->prices->isVariantCard($product) && $this->prices->needsUpdate($product)) {
            $this->prices->apply($product);
        }
    }

    public function saved(Product $product): void
    {
        // VR-07: the variants inherit the card's prices and rule scope, so a change of those recalculates them.
        if ($this->prices->variantsNeedUpdate($product)) {
            $this->prices->recalculateVariantsOf($product);
        }

        // GP-07: the prices of the customer groups follow the retail price and the rule scope of the product.
        // An import queues one recalculation of all touched products at its end (RecalculatePrices), so it skips this.
        if ($this->context->source() !== PriceChangeSource::Import
            && ($product->wasRecentlyCreated || $product->wasChanged(GroupPriceRecalculator::PRODUCT_FIELDS))) {
            $this->groupPrices->recalculate([$product->id]);
        }

        // A bundle is recomputed for its own age and category; a component for anything it passes to its bundles.
        if ($product->wasChanged($product->isBundle() ? ['age_restriction', 'category_id'] : self::COMPONENT_FIELDS)) {
            app(BundleAggregator::class)->touch([$product->id]);
        }
    }

    public function updated(Product $product): void
    {
        $this->history->recordUpdate($product);

        if ($product->wasChanged('slug')) {
            $this->redirects->record('/product/'.$product->getOriginal('slug'), '/product/'.$product->slug);
        }
    }

    /**
     * VR-27: moving a card to the trash takes its variants along; they get the very same deletion time, so that
     * {@see restoring()} brings back exactly them (variants deleted earlier stay deleted).
     */
    public function deleted(Product $product): void
    {
        // Soft deletion fires no `saved`: the group prices of the product and of its variants go away (restore recomputes).
        DB::table('product_group_prices_final')->where('product_id', $product->id)->delete();

        if (! $product->isForceDeleting()) {
            app(BundleAggregator::class)->touch([$product->id]);
        }

        if ($product->isForceDeleting() || ! $product->has_variants || $product->deleted_at === null) {
            return;
        }

        ProductVariant::query()->where('product_id', $product->id)->toBase()->update(['deleted_at' => $product->deleted_at]);
    }

    public function restoring(Product $product): void
    {
        if (! $product->has_variants || $product->deleted_at === null) {
            return;
        }

        ProductVariant::onlyTrashed()
            ->where('product_id', $product->id)
            ->where('deleted_at', $product->deleted_at)
            ->toBase()
            ->update(['deleted_at' => null]);
    }

    /**
     * The variants came back in {@see restoring()}: the stock aggregate follows them (a trashed card is never rolled
     * up, so it may be stale). Prices were recalculated by saved().
     */
    public function restored(Product $product): void
    {
        if ($product->has_variants) {
            $this->aggregator->rollupStock($product->id);
        }

        app(BundleAggregator::class)->touch([$product->id]);
    }

    /** BN-07: a component cannot be deleted for good (the foreign key is the backstop). */
    public function forceDeleting(Product $product): void
    {
        $guard = app(BundleGuard::class);
        $bundles = $guard->bundlesOfProducts([$product->id]);

        if ($bundles !== []) {
            throw BundleException::of('delete_component', ['bundles' => BundleGuard::text($bundles)]);
        }
    }

    /**
     * Permanent deletion removes the photo files (AD-44); soft deletion keeps them.
     */
    public function forceDeleted(Product $product): void
    {
        $this->images->deleteProductDirectory($product);
        $this->redirects->forgetTarget('/product/'.$product->slug);
    }
}
