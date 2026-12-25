<?php

declare(strict_types=1);

namespace App\Enums;

/** DZ-04: what a place of a zone matches. */
enum ZonePlaceType: string
{
    case Region = 'region';
    case City = 'city';
    case PostalPrefix = 'postal_prefix';

    public function label(): string
    {
        return __('delivery.place_type.'.$this->value);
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
