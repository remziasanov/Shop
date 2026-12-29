<?php

declare(strict_types=1);

namespace App\Services\Pricing;

/**
 * A variant named by its ids only, for looking up the rows of a {@see PriceBook} without loading the model.
 */
final readonly class ListUnit implements Priceable
{
    public function __construct(private int $productId, private int $variantId) {}

    public function priceProductId(): int
    {
        return $this->productId;
    }

    public function priceVariantId(): int
    {
        return $this->variantId;
    }

    public function retailPriceKopecks(): int
    {
        return 0;
    }

    public function retailOldPriceKopecks(): ?int
    {
        return null;
    }
}
