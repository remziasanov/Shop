<?php

declare(strict_types=1);

namespace App\Services\Discounts;

use App\Settings\CatalogSettings;
use App\Settings\DiscountSettings;

/**
 * BT-01: «Купите вместе» works only while both its own switch and the automatic discounts are on. Settings only.
 */
final class TogetherFeature
{
    public function __construct(
        private readonly CatalogSettings $catalog,
        private readonly DiscountSettings $discounts,
    ) {}

    public function switchedOn(): bool
    {
        return $this->catalog->together_enabled;
    }

    public function enabled(): bool
    {
        return $this->discounts->enabled && $this->catalog->together_enabled;
    }

    /** BT-04: offers on a card (1…6). */
    public function cardLimit(): int
    {
        return max(1, min($this->catalog->together_card_limit, 6));
    }
}
