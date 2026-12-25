<?php

declare(strict_types=1);

namespace App\Services\Delivery\Carriers\Data;

/** PP-04: one portion; `next` null when it was the last one. */
final readonly class PointsPage
{
    /**
     * @param  list<PointData>  $points
     */
    public function __construct(
        public array $points,
        public ?PointsCursor $next = null,
    ) {}
}
