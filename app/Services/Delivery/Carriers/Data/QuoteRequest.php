<?php

declare(strict_types=1);

namespace App\Services\Delivery\Carriers\Data;

/**
 * DL-08: everything a service learns for a calculation — places, weight, size, declared value (kopecks) and allowed
 * tariffs. Weight, size and value are already rounded up as in the cache key (DL-09).
 */
final readonly class QuoteRequest
{
    /**
     * @param  list<string>  $tariffs
     */
    public function __construct(
        public Place $origin,
        public Place $destination,
        public int $weightG,
        public int $lengthMm,
        public int $widthMm,
        public int $heightMm,
        public int $declaredValue,
        public array $tariffs = [],
    ) {}
}
