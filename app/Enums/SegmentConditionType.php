<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The conditions of a segment (SG-03). All conditions of a segment are joined by «and»; the values inside one by «or».
 */
enum SegmentConditionType: string
{
    case Group = 'group';
    case Registered = 'registered';
    case OrdersCount = 'orders_count';
    case OrdersTotal = 'orders_total';
    case LastOrder = 'last_order';
    case BoughtCategory = 'bought_category';
    case BoughtProduct = 'bought_product';
    case Channel = 'channel';
    case HasTelegram = 'has_telegram';
    case Consent = 'consent';

    public function label(): string
    {
        return __('segments.conditions.'.$this->value);
    }

    /** Whether the condition reads `customer_stats` (SG-04). */
    public function usesStats(): bool
    {
        return in_array($this, [self::OrdersCount, self::OrdersTotal, self::LastOrder, self::Channel], true);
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
