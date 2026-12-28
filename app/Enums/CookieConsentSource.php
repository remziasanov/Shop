<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * CK-14: where the choice was made.
 */
enum CookieConsentSource: string
{
    case Banner = 'banner';
    case Page = 'page';

    public function label(): string
    {
        return __('cookies.sources.'.$this->value);
    }
}
