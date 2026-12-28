<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * CO-04: the three fixed roles inside a company.
 */
enum CompanyRole: string
{
    case Owner = 'owner';
    case Buyer = 'buyer';
    case Viewer = 'viewer';
}
