<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Which address of a promo link a QR code carries (PM-29).
 */
enum PromoQrTarget: string
{
    case Site = 'site';
    case Telegram = 'telegram';

    public function label(): string
    {
        return __('promo_qr.targets.'.$this->value);
    }
}
