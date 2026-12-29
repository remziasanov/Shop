<?php

declare(strict_types=1);

namespace App\Services\Cart;

use App\Enums\QuickOrderLineStatus;

/**
 * QO-05: the result table with its totals.
 */
final readonly class QuickOrderPreview
{
    /**
     * @param  list<QuickOrderLine>  $lines
     */
    public function __construct(public array $lines, public bool $showsPrices) {}

    /**
     * @return list<QuickOrderLine>
     */
    public function of(QuickOrderLineStatus $status): array
    {
        return array_values(array_filter($this->lines, fn (QuickOrderLine $line): bool => $line->status === $status));
    }

    public function found(): int
    {
        return count($this->lines) - count($this->of(QuickOrderLineStatus::NotFound));
    }

    /** Kopecks of the lines ready to add (a hidden quantity has no sum). */
    public function total(): int
    {
        return array_sum(array_map(fn (QuickOrderLine $line): int => $line->sum ?? 0, $this->of(QuickOrderLineStatus::Ready)));
    }
}
