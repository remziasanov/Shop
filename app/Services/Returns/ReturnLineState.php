<?php

declare(strict_types=1);

namespace App\Services\Returns;

use App\Models\OrderItem;

/**
 * One position of an order as the return form shows it (RT-05): sold, already returned, what a return could still take,
 * what was paid for it (kopecks) and the calculated amounts of the posted returns.
 */
final readonly class ReturnLineState
{
    public function __construct(
        public OrderItem $item,
        public int $returned,
        public int $net,
        public int $calculated,
        public bool $gone,
    ) {}

    public function available(): int
    {
        return max(0, $this->item->qty - $this->returned);
    }
}
