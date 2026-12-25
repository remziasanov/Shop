<?php

declare(strict_types=1);

namespace App\Enums;

/** DZ-06: what a zones method does when no zone or tariff matches. */
enum ZoneMiss: string
{
    case Hide = 'hide';
    case Manager = 'manager';

    public function label(): string
    {
        return __('delivery.zone_miss.'.$this->value);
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
