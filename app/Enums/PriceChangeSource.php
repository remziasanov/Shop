<?php

declare(strict_types=1);

namespace App\Enums;

enum PriceChangeSource: string
{
    case Manual = 'manual';
    case Import = 'import';
    case Bulk = 'bulk';
    /** RC-07. */
    case Receiving = 'receiving';
    /** BN-18: the calculated price of a bundle. */
    case Bundle = 'bundle';

    public function label(): string
    {
        return __('pricing.sources.'.$this->value);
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
