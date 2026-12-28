<?php

declare(strict_types=1);

namespace App\Enums;

enum CookieConsentChannel: string
{
    case Site = 'site';
    case Telegram = 'telegram';
}
