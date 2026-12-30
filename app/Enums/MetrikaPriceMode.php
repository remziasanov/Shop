<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * AN-06: which unit price the Metrika e-commerce events carry.
 */
enum MetrikaPriceMode: string
{
    /** What the visitor pays: the group, tier and contract prices (as it was). */
    case Buyer = 'buyer';

    /** The retail price, so that the reports of the counter show no difference between buyers. */
    case Retail = 'retail';
}
