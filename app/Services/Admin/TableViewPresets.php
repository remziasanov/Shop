<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Enums\AdminTable;
use App\Enums\OrderChannel;
use App\Enums\OrderQuickFilter;
use App\Enums\OrderStatus;
use App\Services\Orders\StaffOptions;
use App\Settings\OrderDeskSettings;
use App\Settings\WarehouseSettings;

/**
 * RP-19: the ready-made views, defined in code. Each one is an ordinary view state (ordinary filters of the table), it
 * is offered only while the feature it needs is on and the administrator has not hidden it.
 *
 * @phpstan-type Preset array{table: AdminTable, state: array<string, mixed>, available: bool}
 */
final class TableViewPresets
{
    public function __construct(
        private readonly OrderDeskSettings $desk,
        private readonly WarehouseSettings $warehouse,
    ) {}

    /**
     * @return array<string, Preset> every preset by its code
     */
    private function definitions(): array
    {
        $desk = $this->desk;
        $orders = fn (string $filter, string $value, bool $available = true): array => [
            'table' => AdminTable::Orders,
            'state' => ['tab' => 'all', 'filters' => [$filter => ['value' => $value]]],
            'available' => $available,
        ];
        $quick = fn (OrderQuickFilter $filter): array => $orders('quick', $filter->value, $filter->isAvailable($desk));
        $products = fn (array $filters, bool $available = true): array => ['table' => AdminTable::Products, 'state' => ['filters' => $filters], 'available' => $available];

        return [
            'new' => $orders('status', OrderStatus::New->value),
            'mine' => $orders('manager', StaffOptions::MINE, $desk->manager_field_enabled),
            'expiring_today' => $quick(OrderQuickFilter::ExpiringToday),
            'awaiting_payment' => $quick(OrderQuickFilter::AwaitingPayment),
            'paid_not_shipped' => $quick(OrderQuickFilter::PaidNotShipped),
            'shipped_no_tracking' => $quick(OrderQuickFilter::ShippedNoTracking),
            'returns_unpaid' => $quick(OrderQuickFilter::ReturnsUnpaid),
            'manual' => $orders('channel', OrderChannel::Manual->value, $desk->manual_order_enabled),
            'low_stock' => $products(['stock' => ['value' => 'low']]),
            'out_of_stock' => $products(['stock' => ['value' => 'out']]),
            // LS-05: what is low or out, by the thresholds of the units.
            'reorder' => $products(['stock' => ['value' => 'reorder']], $this->warehouse->low_stock_enabled),
            'no_photo' => $products(['no_photos' => ['isActive' => true]]),
            'no_cost' => $products(['no_cost' => ['isActive' => true]]),
            'disabled' => $products(['is_active' => ['value' => '0']]),
        ];
    }

    /**
     * The presets of a table that are offered now: saved views on, feature on, not hidden.
     *
     * @return array<string, array<string, mixed>> code => view state
     */
    public function visible(AdminTable $table): array
    {
        if (! $this->desk->saved_views_enabled) {
            return [];
        }

        $result = [];

        foreach ($this->definitions() as $code => $preset) {
            if ($preset['table'] === $table && $preset['available'] && ! in_array($code, $this->desk->saved_views_hidden_presets, true)) {
                $result[$code] = $preset['state'];
            }
        }

        return $result;
    }

    public static function label(string $code): string
    {
        return __('table_views.presets.'.$code);
    }

    /**
     * Every preset for the settings list, «Обращения: Новые».
     *
     * @return array<string, string>
     */
    public function settingOptions(): array
    {
        $options = [];

        foreach ($this->definitions() as $code => $preset) {
            $options[$code] = $preset['table']->label().': '.self::label($code);
        }

        return $options;
    }
}
