<?php

declare(strict_types=1);

namespace App\Services\Loyalty;

/** Points checked and applied to an order under the account lock, not yet written to the journal. */
final readonly class PendingSpend
{
    public function __construct(
        public LoyaltyBook $book,
        public int $points,
    ) {}
}
