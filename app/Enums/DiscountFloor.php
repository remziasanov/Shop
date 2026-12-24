<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * DS-11: the lowest price automatic discounts may reach.
 */
enum DiscountFloor: string
{
    case None = 'none';
    case Cost = 'cost';

    public function label(): string
    {
        return __('discounts.floors.'.$this->value);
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
