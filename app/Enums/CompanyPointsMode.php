<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * CO-05: who gets the points of company orders.
 */
enum CompanyPointsMode: string
{
    case Buyer = 'buyer';
    case None = 'none';
}
