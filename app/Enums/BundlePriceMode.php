<?php

declare(strict_types=1);

namespace App\Enums;

/** BN-17. */
enum BundlePriceMode: string
{
    case Fixed = 'fixed';
    case Percent = 'percent';
    case Amount = 'amount';

    public function label(): string
    {
        return __('bundles.price_modes.'.$this->value);
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
