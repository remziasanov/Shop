<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * CO-06: whose customer group applies when buying for a company.
 */
enum CompanyGroupSource: string
{
    case Owner = 'owner';
    case Own = 'own';
}
