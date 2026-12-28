<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * CK-06: the button of the banner or the settings page that sent the form.
 */
enum CookieConsentButton: string
{
    case All = 'all';
    case Necessary = 'necessary';
    case Save = 'save';
}
