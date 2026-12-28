<?php

declare(strict_types=1);

namespace App\Enums;

enum CookieConsentChannel: string
{
    case Site = 'site';
    case Telegram = 'telegram';

    public function label(): string
    {
        return __('cookies.channels.'.$this->value);
    }
}
