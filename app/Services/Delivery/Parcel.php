<?php

declare(strict_types=1);

namespace App\Services\Delivery;

/**
 * The estimated parcel of a set of units (WD-04): grams and millimetres, longest side first.
 */
final readonly class Parcel
{
    public function __construct(
        public int $weightG,
        public int $lengthMm,
        public int $widthMm,
        public int $heightMm,
        /** A default weight or size was used. */
        public bool $estimated,
    ) {}
}
