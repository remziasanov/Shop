<?php

declare(strict_types=1);

namespace App\Enums;

/** DL-06: what a carrier method delivers to. */
enum CarrierService: string
{
    case Pickup = 'pickup';
    case Courier = 'courier';
    case Post = 'post';

    public function label(): string
    {
        return __('delivery.service.'.$this->value);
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
