<?php

declare(strict_types=1);

namespace App\Services\Sales;

use App\Enums\SalesMode;
use App\Services\Access\AccessSet;
use App\Services\Access\ViewerContext;
use App\Services\Bundles\BundleFeatures;
use App\Services\Stock\Stockable;
use App\Settings\SalesSettings;

/**
 * Effective sales mode adjusted by stock (TZ 5.6). Pure: depends only on the stockable's current attributes, the
 * resolved mode (clamped by the viewer's customer group, CG-07) and the sales settings, and runs no queries of its own
 * (a variant needs its `product` relation loaded). Storefront only: admin code uses {@see SalesModeResolver} directly.
 *
 * The unit is a {@see Stockable} (VR-13): the sales mode, category and price-on-request flag come from the product card,
 * the quantity from the product itself or from the variant.
 */
final class AvailabilityService
{
    public function __construct(
        private readonly SalesModeResolver $resolver,
        private readonly SalesSettings $settings,
        private readonly ViewerContext $viewer,
    ) {}

    public function actionsFor(Stockable $stockable): ProductActions
    {
        return $this->actionsForAccess($stockable, $this->viewer->access());
    }

    /**
     * The same rule for an explicitly given access set (no viewer): the batch path of the YML feed (FD-07), which builds for
     * «Гость» in the queue. Runs no query when the variant has its `product` relation set and the category tree is cached.
     */
    public function actionsForAccess(Stockable $stockable, AccessSet $access): ProductActions
    {
        $product = $stockable->stockProduct();
        $mode = $this->resolver->resolve($product, $access)->mode;
        $showPrice = ! $product->price_on_request && $access->showsPrices();
        $hasCart = $mode === SalesMode::Cart || $mode === SalesMode::Both;
        $hasReservation = $mode === SalesMode::Reservation || $mode === SalesMode::Both;

        if ($mode === SalesMode::Showcase) {
            return new ProductActions($mode, false, false, false, false, false, null, $showPrice);
        }

        if ($mode === SalesMode::Inquiry) {
            return new ProductActions($mode, false, false, true, false, false, null, $showPrice);
        }

        // BN-06: a bundle with a broken component is out of stock, never «под заказ», whatever the stock switch says.
        if ($product->isBundle() && ($product->bundle_issue !== null || ! app(BundleFeatures::class)->active())) {
            return new ProductActions($mode, false, false, true, false, true, 0, $showPrice, 0);
        }

        $available = $this->settings->stock_tracking ? $stockable->availableQty() : null;

        if ($available === null) {
            // Stock is not tracked: no limits.
            return new ProductActions($mode, $hasCart, $hasReservation, false, false, false, null, $showPrice);
        }

        if ($available > 0) {
            return new ProductActions(
                $mode,
                $hasCart,
                $hasReservation,
                false,
                false,
                false,
                $this->settings->allow_backorder ? null : $available,
                $showPrice,
                $available,
            );
        }

        if ($this->settings->allow_backorder && $hasCart) {
            return new ProductActions($mode, true, false, false, true, false, null, $showPrice, 0);
        }

        return new ProductActions($mode, false, false, true, false, true, 0, $showPrice, 0);
    }
}
