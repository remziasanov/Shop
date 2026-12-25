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
    /** BT-02: «a product and a companion at a discount». */
    case Together = 'together';

    public function label(): string
    {
        return __('discounts.types.'.$this->value);
    }

    /**
     * BT-01: the «Купите вместе» kind is offered only while the feature works.
     *
     * @return array<string, string>
     */
    public static function options(bool $together = false): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            if ($case === self::Together && ! $together) {
                continue;
            }

            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
