<?php

declare(strict_types=1);

namespace App\Enums;

/** DL-02: delivery services; the codes are shared with the tracking services (TR-02). */
enum CarrierCode: string
{
    case Cdek = 'cdek';
    case Pochta = 'pochta';
    case Boxberry = 'boxberry';
    case Yandex = 'yandex';
}
