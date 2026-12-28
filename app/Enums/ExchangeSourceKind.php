<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * IX-02: where an exchange file comes from.
 */
enum ExchangeSourceKind: string
{
    case Url = 'url';
    case Folder = 'folder';
}
