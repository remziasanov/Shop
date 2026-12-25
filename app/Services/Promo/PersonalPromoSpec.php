<?php

declare(strict_types=1);

namespace App\Services\Promo;

use App\Enums\PromoType;

/**
 * What a personal code gives (SG-11, AC-07, ML-19). Money is a decimal string in rubles.
 */
final readonly class PersonalPromoSpec
{
    public function __construct(
        /** Name of the system batch the code is counted in, e.g. «Брошенная корзина, декабрь 2026». */
        public string $batchName,
        public string $prefix,
        public PromoType $type,
        public ?string $value,
        public int $days,
        public ?string $minOrderAmount = null,
        public bool $stackable = false,
        public bool $appliesToDiscounted = true,
    ) {}
}
