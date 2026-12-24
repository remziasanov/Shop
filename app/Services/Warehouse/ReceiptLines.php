<?php

declare(strict_types=1);

namespace App\Services\Warehouse;

use App\Models\StockReceiptItem;

/**
 * A summary of adding lines to a draft (RC-03): how many lines the file or the form brought in and the warnings about
 * merged lines whose prices differed.
 */
final readonly class ReceiptLines
{
    /**
     * @param  list<StockReceiptItem>  $items  the lines written or changed
     * @param  list<string>  $warnings
     */
    public function __construct(public array $items, public array $warnings = []) {}
}
