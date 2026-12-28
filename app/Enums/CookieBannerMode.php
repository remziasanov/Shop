<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * CK-01: the mode of the cookie banner.
 */
enum CookieBannerMode: string
{
    case Simple = 'simple';
    case Choice = 'choice';

    public function label(): string
    {
        return __('cookies.modes.'.$this->value);
    }
}
