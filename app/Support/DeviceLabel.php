<?php

declare(strict_types=1);

namespace App\Support;

/**
 * «Chrome, Windows»: a short reading of a user agent for the sign-in journal (LJ-06), without libraries.
 */
final class DeviceLabel
{
    private const BROWSERS = ['YaBrowser' => 'Яндекс Браузер', 'Edg' => 'Edge', 'OPR' => 'Opera', 'SamsungBrowser' => 'Samsung Internet', 'Firefox' => 'Firefox', 'Chrome' => 'Chrome', 'Safari' => 'Safari'];

    private const SYSTEMS = ['Windows' => 'Windows', 'Android' => 'Android', 'iPhone' => 'iPhone', 'iPad' => 'iPad', 'Mac OS' => 'macOS', 'Linux' => 'Linux'];

    public static function of(?string $userAgent): string
    {
        if ($userAgent === null || trim($userAgent) === '') {
            return __('security.device.unknown');
        }

        $parts = [];

        foreach ([self::BROWSERS, self::SYSTEMS] as $map) {
            foreach ($map as $needle => $name) {
                if (str_contains($userAgent, $needle)) {
                    $parts[] = $name;

                    break;
                }
            }
        }

        return $parts === [] ? __('security.device.unknown') : implode(', ', $parts);
    }
}
