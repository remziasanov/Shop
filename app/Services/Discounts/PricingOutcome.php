<?php

declare(strict_types=1);

namespace App\Services\Discounts;

use App\Services\Promo\PromoLine;
use App\Services\Promo\PromoResult;

/**
 * The chosen variant of DS-12. `lines` are the promo lines with the automatic discounts of that variant.
 */
final readonly class PricingOutcome
{
    /**
     * @param  list<PromoLine>  $lines
     */
    public function __construct(
        public DiscountResult $discounts,
        public ?PromoResult $promo,
        public array $lines,
        /** Variant A: every automatic discount, without the code. */
        public DiscountResult $all,
        /** The variant with the code won, but some automatic discounts are not part of it. */
        public bool $partial = false,
    ) {}
}
