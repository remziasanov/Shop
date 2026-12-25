<?php

declare(strict_types=1);

namespace App\Enums;

/** AH-02: what is suggested. */
enum HintKind: string
{
    case City = 'city';
    case Street = 'street';
}
