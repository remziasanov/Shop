<?php

declare(strict_types=1);

namespace App\Enums;

use App\Settings\OrderDeskSettings;
use App\Settings\WarehouseSettings;

/**
 * RP-19: the ready-made conditions of the request list that no single ordinary filter expresses. They are the «Отбор»
 * filter of the list, shown while saved views are on, so a view applies them like any other filter.
 */
enum OrderQuickFilter: string
{
    case ExpiringToday = 'expiring_today';
    case AwaitingPayment = 'awaiting_payment';
    case PaidNotShipped = 'paid_not_shipped';
    case ShippedNoTracking = 'shipped_no_tracking';
    /** RT-21: a return whose money is not given back. */
    case ReturnsUnpaid = 'returns_unpaid';

    public function label(): string
    {
        return __('table_views.quick.'.$this->value);
    }

    /** Whether the feature the condition needs is on. */
    public function isAvailable(OrderDeskSettings $desk): bool
    {
        return $desk->saved_views_enabled && match ($this) {
            self::ExpiringToday => true,
            self::AwaitingPayment, self::PaidNotShipped => $desk->payments_enabled,
            self::ShippedNoTracking => $desk->tracking_enabled,
            self::ReturnsUnpaid => $desk->payments_enabled && app(WarehouseSettings::class)->returns_enabled,
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(OrderDeskSettings $desk): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            if ($case->isAvailable($desk)) {
                $options[$case->value] = $case->label();
            }
        }

        return $options;
    }
}
