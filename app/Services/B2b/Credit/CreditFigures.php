<?php

declare(strict_types=1);

namespace App\Services\B2b\Credit;

/**
 * CR-03: the debt of one account in kopecks, computed from the orders and their payment figures, never stored.
 */
final readonly class CreditFigures
{
    public function __construct(public int $debt, public int $overdue) {}

    /** What can still be taken within the limit, never below zero. */
    public function available(int $limit): int
    {
        return max(0, $limit - $this->debt);
    }
}
