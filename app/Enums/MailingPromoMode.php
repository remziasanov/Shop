<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Promo code of a mailing (ML-19).
 */
enum MailingPromoMode: string
{
    case None = 'none';
    case Shared = 'shared';
    case Personal = 'personal';
}
