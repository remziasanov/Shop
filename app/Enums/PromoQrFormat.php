<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * File format of a promo link QR code (PM-30, PM-31).
 */
enum PromoQrFormat: string
{
    case Png = 'png';
    case Svg = 'svg';

    public function contentType(): string
    {
        return match ($this) {
            self::Png => 'image/png',
            self::Svg => 'image/svg+xml',
        };
    }
}
