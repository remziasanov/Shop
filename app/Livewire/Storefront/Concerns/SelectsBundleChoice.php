<?php

declare(strict_types=1);

namespace App\Livewire\Storefront\Concerns;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Bundles\BundleAvailability;
use App\Services\Bundles\BundleChoice;

/**
 * BN-62: the variants chosen in the «В комплекте» block for the cart, reservation and inquiry components of a bundle.
 * Set from the browser without a request; only ids, and the server checks them against the composition on every use.
 * A separate component per action keeps the state of the ordinary product page as it was.
 */
trait SelectsBundleChoice
{
    /** @var array<int|string, mixed> variant id by card id */
    public array $choice = [];

    /**
     * @return array<int, int>
     */
    protected function chosenVariants(): array
    {
        return BundleChoice::fromInput($this->choice);
    }

    /**
     * The card with the figures of the chosen variants; null while the choice is not complete and allowed.
     */
    protected function unitOf(Product $product): Product|ProductVariant|null
    {
        $choice = app(BundleChoice::class);
        $quote = app(BundleAvailability::class)->forView($product);
        $resolved = $quote === null || $quote->issue !== null ? null : $choice->resolve($quote->parts, $this->chosenVariants());

        return $resolved === null ? null : $choice->card($product, $resolved);
    }

    protected function variantError(Product $product): string
    {
        $quote = app(BundleAvailability::class)->forView($product);

        return $quote === null || $quote->issue !== null
            ? __('bundles.cart.unavailable')
            : app(BundleChoice::class)->refusal($quote->parts, $this->chosenVariants());
    }

    /**
     * The card of the first choosable row without a valid choice, to move the focus there.
     */
    protected function missingChoice(Product $product): ?int
    {
        $chosen = $this->chosenVariants();

        foreach (BundleChoice::open(app(BundleAvailability::class)->forView($product)->parts ?? []) as $part) {
            if (! isset($chosen[$part->productId])) {
                return $part->productId;
            }
        }

        return null;
    }
}
