<?php

declare(strict_types=1);

namespace App\Enums;

/** DZ-02: how the price of a delivery method row is calculated. */
enum DeliveryKind: string
{
    case Fixed = 'fixed';
    case Zones = 'zones';
    case Carrier = 'carrier';

    public function label(): string
    {
        return __('delivery.kind.'.$this->value);
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
