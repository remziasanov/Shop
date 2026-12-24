<?php

declare(strict_types=1);

namespace App\Services\Stock;

use App\Models\Product;
use App\Models\ProductVariant;

/**
 * The figures of the locked units before an operation changes them (SJ-03).
 */
final readonly class StockWatch
{
    /**
     * @param  list<array{unit: Product|ProductVariant, stock: int|null, reserved: int}>  $entries
     */
    public function __construct(public array $entries) {}
}
