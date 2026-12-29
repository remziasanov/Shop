<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use App\Enums\ContractPriceMode;

/**
 * CP-03, CP-05: the contract price list of the viewer of a price, carried by the viewer's customer group instance
 * ({@see App\Models\CustomerGroup::$contractList}). Only the id and the mode: the validity (dates, «active») is checked
 * by the query that loads the rows, so a list that expired stops working with the next load.
 */
final readonly class ContractList
{
    public function __construct(
        public int $id,
        public ContractPriceMode $mode,
    ) {}
}
