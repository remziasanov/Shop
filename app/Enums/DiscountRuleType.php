<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * DS-03: kind of an automatic discount rule; `nth_item` is «every (N+1)-th item with a discount».
 */
enum DiscountRuleType: string
{
    case Percent = 'percent';
    case Fixed = 'fixed';
    case NthItem = 'nth_item';

    public function label(): string
    {
        return __('discounts.types.'.$this->value);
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
