<?php

declare(strict_types=1);

namespace App\Services\Discounts;

use App\Services\Promo\PromoLine;

/**
 * One row of the «order» part as {@see DiscountEngine} sees it. Money is integer kopecks. `discounted`: the row is on the
 * shop's own promotion (PM-05); `manual`: the price was typed by a manager, such a row takes no discount (DS-07).
 */
final readonly class DiscountLine
{
    public function __construct(
        public int|string $key,
        public int $productId,
        public ?int $variantId,
        public ?int $categoryId,
        public ?string $brand,
        public int $qty,
        public int $unitPrice,
        public bool $discounted = false,
        public bool $manual = false,
        /** DS-11: the purchase price of a unit, null when it is not set. */
        public ?int $costPrice = null,
    ) {}

    public static function fromPromoLine(PromoLine $line, ?int $costPrice = null, bool $manual = false): self
    {
        return new self($line->key, $line->productId, $line->variantId, $line->categoryId, $line->brand, $line->qty, $line->unitPrice, $line->promoOldPrice !== null, $manual, $costPrice);
    }

    public function total(): int
    {
        return $this->unitPrice * $this->qty;
    }
}
