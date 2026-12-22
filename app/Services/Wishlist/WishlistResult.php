<?php

declare(strict_types=1);

namespace App\Services\Wishlist;

/**
 * Answer of a toggle (WL-04): ids and numbers only, never names or prices (WL-09).
 */
final readonly class WishlistResult
{
    /**
     * @param  list<int>  $ids  newest first
     */
    public function __construct(
        public array $ids,
        public bool $added,
    ) {}

    /**
     * @return array{ids: list<int>, count: int, added: bool}
     */
    public function toArray(): array
    {
        return ['ids' => $this->ids, 'count' => count($this->ids), 'added' => $this->added];
    }
}
