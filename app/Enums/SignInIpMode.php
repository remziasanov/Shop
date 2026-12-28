<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * LJ-04: how much of the address the sign-in journal keeps.
 */
enum SignInIpMode: string
{
    case Full = 'full';
    case Masked = 'masked';
    case None = 'none';

    public function label(): string
    {
        return __('security.ip_mode.'.$this->value);
    }
}
