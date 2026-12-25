<?php

declare(strict_types=1);

namespace App\Services\Delivery\Carriers\Data;

/** PP-04: where a synchronisation is; `state` belongs to the driver (page, region, token), it is stored as JSON. */
final readonly class PointsCursor
{
    /**
     * @param  list<string>  $regions  region codes to load; empty = all
     * @param  array<string, scalar|null>  $state
     */
    public function __construct(
        public array $regions = [],
        public array $state = [],
    ) {}
}
