<?php

declare(strict_types=1);

namespace App\Enums;

enum StaffSignInChannel: string
{
    case Admin = 'admin';
    case Telegram = 'telegram';

    public function label(): string
    {
        return __('security.channel.'.$this->value);
    }
}
