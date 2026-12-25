<?php

declare(strict_types=1);

namespace App\Enums;

/** DL-02: delivery services; the codes are shared with the tracking services (TR-02). `fake` is the test service (DL-15). */
enum CarrierCode: string
{
    case Cdek = 'cdek';
    case Pochta = 'pochta';
    case Boxberry = 'boxberry';
    case Yandex = 'yandex';
    case Fake = 'fake';

    public function label(): string
    {
        return __('delivery.carriers.'.$this->value);
    }

    /** The name of a settings property of the service, e.g. `cdek_secrets`. */
    public function setting(string $suffix): string
    {
        return $this->value.'_'.$suffix;
    }
}
