<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * IX-08: a bundle as one line or as its components.
 */
enum ExchangeOrdersBundles: string
{
    case Bundle = 'bundle';
    case Parts = 'parts';
}
