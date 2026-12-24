<?php

declare(strict_types=1);

namespace App\Services\Collections;

/**
 * Display data of a collection tile (PB-03, CL-15).
 */
final readonly class CollectionTile
{
    public function __construct(
        public string $name,
        public string $url,
        public int $count,
        public ?string $image = null,
    ) {}
}
