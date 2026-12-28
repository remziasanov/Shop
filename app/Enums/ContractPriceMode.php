<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * CP-03: how a contract price combines with the ordinary price.
 */
enum ContractPriceMode: string
{
    case Fixed = 'fixed';
    case Best = 'best';
}
