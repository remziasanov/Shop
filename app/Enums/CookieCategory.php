<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * CK-02: the cookie categories. «Necessary» cannot be refused.
 */
enum CookieCategory: string
{
    case Necessary = 'necessary';
    case Analytics = 'analytics';
    case Marketing = 'marketing';
}
