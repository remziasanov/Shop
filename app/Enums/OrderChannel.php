<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where a request came from (TM-14): the site in a browser, the installed app (PWA, MB-23) or the Telegram Mini App.
 * `telegram` is set by the server only, a client can never send it (see OrderChannelResolver). `manual` marks an order
 * entered by a staff member in the admin panel (DO-03); no storefront request can carry it.
 */
enum OrderChannel: string
{
    case Web = 'web';
    case Pwa = 'pwa';
    case Telegram = 'telegram';
    case Manual = 'manual';

    public function label(): string
    {
        return __('pwa.channel.'.$this->value);
    }

    public function color(): string
    {
        return match ($this) {
            self::Web => 'gray',
            self::Pwa => 'info',
            self::Telegram => 'success',
            self::Manual => 'warning',
        };
    }

    /**
     * The channels offered in filters and widgets: «Вручную» only while manual orders are on (NF-81).
     *
     * @return array<string, string>
     */
    public static function options(bool $withManual = true): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            if ($case === self::Manual && ! $withManual) {
                continue;
            }

            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
