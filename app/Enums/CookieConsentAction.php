<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * CK-14: what the visitor did.
 */
enum CookieConsentAction: string
{
    case AcceptAll = 'accept_all';
    case Necessary = 'necessary';
    case Custom = 'custom';
    case Withdraw = 'withdraw';

    public function label(): string
    {
        return __('cookies.actions.'.$this->value);
    }
}
