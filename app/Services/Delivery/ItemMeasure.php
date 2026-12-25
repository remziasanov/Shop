<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Enums\MeasureSource;

/**
 * Weight and dimensions of one unit and where each came from (WD-03).
 */
final readonly class ItemMeasure
{
    public function __construct(
        public int $weightG,
        public int $lengthMm,
        public int $widthMm,
        public int $heightMm,
        public MeasureSource $weightSource,
        public MeasureSource $dimensionsSource,
        /** Name of the category that gave the weight, when one did. */
        public ?string $weightCategory = null,
    ) {}

    /** WD-04: a default was used, so the parcel is only an estimate. */
    public function isEstimate(): bool
    {
        return $this->weightSource->isDefault() || $this->dimensionsSource->isDefault();
    }
}
