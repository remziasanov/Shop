<?php

declare(strict_types=1);

namespace App\Services\Bundles;

use App\Enums\AgeRestriction;
use App\Enums\BundleIssue;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Age\AgeRestrictionResolver;
use App\Services\Delivery\DeliveryFeatures;
use App\Services\Delivery\ItemMeasures;
use App\Settings\SalesSettings;
use Illuminate\Support\Collection;

/**
 * BN-06, BN-11: the single calculation of «how many bundles can be assembled». The card, the cart, the checkout, the
 * admin preview and the cache of the lists use it; a sale is still decided by the stock of the components under lock.
 */
final class BundleAvailability
{
    public function __construct(
        private readonly BundleLoader $loader,
        private readonly SalesSettings $sales,
        private readonly AgeRestrictionResolver $age,
        private readonly DeliveryFeatures $delivery,
        private readonly ItemMeasures $measures,
        private readonly BundleFeatures $features,
    ) {}

    /**
     * Quotes of several bundles, three queries whatever their number (the bundles are read with the components).
     *
     * @param  list<int>  $bundleIds
     * @param  iterable<Product>  $bundles  already loaded bundle cards (not read again)
     * @return array<int, BundleQuote> by bundle id
     */
    public function quote(array $bundleIds, iterable $bundles = []): array
    {
        if ($bundleIds === []) {
            return [];
        }

        $rows = $this->loader->rows($bundleIds);
        $cards = [];

        foreach ($bundles as $bundle) {
            $cards[$bundle->id] = $bundle;
        }

        $missing = array_values(array_diff($bundleIds, array_keys($cards)));
        $products = $this->loader->products(array_values(array_unique([...$this->loader->productIds($rows), ...$missing])));
        [$variants, $labels, $axes] = $this->loader->labelledVariants($this->loader->variantIds($rows), $this->loader->openProductIds($rows));
        $parts = $this->loader->assemble($rows, $products, $variants, $labels, $axes);
        $quotes = [];

        foreach ($bundleIds as $id) {
            $bundle = $cards[$id] ?? $products->get($id);

            if ($bundle !== null) {
                $quotes[$id] = $this->evaluate($bundle, $parts[$id] ?? []);
            }
        }

        return $quotes;
    }

    /**
     * @param  list<BundlePart>  $parts
     * @param  bool|null  $tracking  null: the shop setting; false: nothing limits the number
     */
    public function evaluate(Product $bundle, array $parts, ?bool $tracking = null): BundleQuote
    {
        $issue = $this->issueOf($bundle, $parts);

        if ($issue !== null) {
            return new BundleQuote($bundle, $issue, 0, null, $parts);
        }

        $qty = null;
        $limiting = null;

        if ($tracking ?? $this->sales->stock_tracking) {
            foreach ($parts as $part) {
                $possible = $part->isOpen() ? $this->openCapacity($part) : $this->capacity($part);

                if ($possible !== null && ($qty === null || $possible < $qty)) {
                    $qty = $possible;
                    $limiting = $part;
                }
            }
        }

        return new BundleQuote($bundle, null, $qty, $limiting, $parts);
    }

    /** How many bundles one fixed part allows, null when nothing limits it. */
    private function capacity(BundlePart $part): ?int
    {
        $unit = $part->unit();

        return $unit === null || $unit->stock_qty === null ? null : intdiv(max($unit->stock_qty - $unit->reserved_qty, 0), $part->qty);
    }

    /**
     * BN-60 (a): of a choosable row the sum over its allowed variants; a variant without stock tracking lifts the limit.
     */
    private function openCapacity(BundlePart $part): ?int
    {
        $sum = 0;

        foreach ($part->options as $option) {
            $possible = $this->capacity($option);

            if ($possible === null) {
                return null;
            }

            $sum += $possible;
        }

        return $sum;
    }

    /**
     * BN-06: the first reason that applies, null when every component is fine.
     *
     * @param  list<BundlePart>  $parts
     */
    public function issueOf(Product $bundle, array $parts): ?BundleIssue
    {
        if ($parts === []) {
            return BundleIssue::Empty;
        }

        $issues = [];

        foreach ($parts as $part) {
            $product = $part->product;
            $variant = $part->variant;

            if ($product === null || $product->trashed() || ($part->variantId !== null && ($variant === null || $variant->trashed()))) {
                $issues[BundleIssue::ComponentDeleted->value] = BundleIssue::ComponentDeleted;
            } elseif (($part->variantId === null && ! $part->isOpen()) === (bool) $product->has_variants) {
                $issues[BundleIssue::ComponentVariants->value] = BundleIssue::ComponentVariants;
            } elseif (! $product->is_active || ($variant !== null && ! $variant->is_active)) {
                $issues[BundleIssue::ComponentInactive->value] = BundleIssue::ComponentInactive;
            } elseif ($product->price_on_request) {
                $issues[BundleIssue::ComponentRequest->value] = BundleIssue::ComponentRequest;
            }
        }

        foreach ([BundleIssue::ComponentDeleted, BundleIssue::ComponentVariants, BundleIssue::ComponentInactive, BundleIssue::ComponentRequest] as $issue) {
            if (isset($issues[$issue->value])) {
                return $issue;
            }
        }

        // BN-59: decided by the switch of this moment, never by the cache.
        $open = BundleChoice::open($parts);

        if ($open !== [] && ! $this->features->choiceAllowed()) {
            return BundleIssue::ChoiceOff;
        }

        foreach ($open as $part) {
            if ($part->options === []) {
                return BundleIssue::ChoiceEmpty;
            }
        }

        $required = $this->strictestAge($parts);

        return $required !== null && AgeRestriction::max($this->age->forProduct($bundle), $required) !== $this->age->forProduct($bundle)
            ? BundleIssue::Age
            : null;
    }

    /**
     * BN-08: the strictest restriction among the components, their categories included.
     *
     * @param  list<BundlePart>  $parts
     */
    public function strictestAge(array $parts): ?AgeRestriction
    {
        $strictest = null;

        foreach ($parts as $part) {
            if ($part->product !== null) {
                $strictest = AgeRestriction::max($strictest, $this->age->forProduct($part->product));
            }
        }

        return $strictest;
    }

    /**
     * Puts the live figures on the loaded bundle card (BN-12) so that availability, buttons, weight and parcel estimate
     * work unchanged. In memory only: the originals are synced, so a later save writes none of them.
     */
    public function hydrate(Product $bundle, BundleQuote $quote): void
    {
        $bundle->setRawAttributes(array_merge($bundle->getAttributes(), [
            'stock_qty' => $quote->qty,
            'reserved_qty' => 0,
            'bundle_issue' => $quote->issue?->value,
        ], $this->weight($bundle, $quote->parts)), true);
    }

    /**
     * BN-38: a bundle without its own weight weighs what its parts weigh.
     *
     * @param  list<BundlePart>  $parts
     * @return array{}|array{weight_g: int}
     */
    private function weight(Product $bundle, array $parts): array
    {
        // A choosable row has no weight until it is resolved.
        if ($bundle->weight_g !== null || $parts === [] || BundleChoice::open($parts) !== [] || ! $this->delivery->dimensions()) {
            return [];
        }

        $weight = 0;

        foreach ($parts as $part) {
            $weight += $this->measures->for($part->product, $part->variant)->weightG * $part->qty;
        }

        return ['weight_g' => $weight];
    }

    /**
     * Quotes and hydrates the bundles among the loaded cards; nothing (no query) when there is none.
     *
     * @param  iterable<Product>  $products
     * @return array<int, BundleQuote> by bundle id
     */
    public function hydrateAll(iterable $products): array
    {
        $bundles = [];

        foreach ($products as $product) {
            if ($product->isBundle()) {
                $bundles[$product->id] = $product;
            }
        }

        if ($bundles === []) {
            return [];
        }

        $quotes = $this->quote(array_keys($bundles), $bundles);

        foreach ($products as $product) {
            if (isset($quotes[$product->id])) {
                $this->hydrate($product, $quotes[$product->id]);
            }
        }

        return $quotes;
    }

    /**
     * {@see hydrateAll()} for one bundle card of a storefront page, remembered for the request: the page and its
     * components ask about the same card. Never used by anything that writes.
     */
    public function forView(Product $bundle): ?BundleQuote
    {
        if (! $bundle->isBundle()) {
            return null;
        }

        $key = 'bundle.quote.'.$bundle->id;
        $quote = request()->attributes->get($key);

        if ($quote instanceof BundleQuote) {
            $this->hydrate($bundle, $quote);

            return $quote;
        }

        $quote = $this->hydrateAll([$bundle])[$bundle->id] ?? null;
        request()->attributes->set($key, $quote);

        return $quote;
    }

    /**
     * Units of stock of a set of parts by unit key, for {@see CartDemand}.
     *
     * @param  Collection<int, BundleQuote>|array<int, BundleQuote>  $quotes
     * @return array<string, Product|ProductVariant>
     */
    public function units(iterable $quotes): array
    {
        $units = [];

        foreach ($quotes as $quote) {
            foreach ($quote->parts as $part) {
                $unit = $part->isOpen() ? null : $part->unit();

                if ($unit !== null) {
                    $units[$part->unitKey()] = $unit;
                }
            }
        }

        return $units;
    }
}
