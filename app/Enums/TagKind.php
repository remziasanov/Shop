<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * AR-02: what a tag is put on.
 */
enum TagKind: string
{
    case Order = 'order';
    case Customer = 'customer';
}
