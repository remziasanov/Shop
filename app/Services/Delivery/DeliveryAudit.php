<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Enums\ShipmentEnvironment;
use App\Enums\ShipmentState;
use App\Models\OrderDelivery;
use App\Models\Shipment;
use App\Services\Sales\CheckoutMethods;

/** NF-130: `shop:delivery --audit` only reports; order identifiers, no numbers of parcels or persons. */
final class DeliveryAudit
{
    public function __construct(private readonly CheckoutMethods $methods) {}

    /** @return list<string> */
    public function run(): array
    {
        // A row following a number typed by hand may stand next to a shipment being registered (SH-06).
        $double = Shipment::query()->where('is_manual', false)->whereIn('state', ShipmentState::activeValues())->select('order_id')
            ->groupBy('order_id')->havingRaw('count(*) > 1')->pluck('order_id')->all();
        $mismatch = Shipment::query()->toBase()->join('orders', 'orders.id', '=', 'shipments.order_id')
            ->where('shipments.state', ShipmentState::Registered->value)->where('shipments.environment', ShipmentEnvironment::Production->value)
            ->whereNotNull('shipments.tracking_number')->whereNotNull('orders.tracking_number')
            ->whereColumn('orders.tracking_number', '!=', 'shipments.tracking_number')->pluck('orders.id')->all();
        $unscheduled = Shipment::query()->where('state', ShipmentState::Registered->value)->whereNull('next_check_at')->whereNull('tracking_stopped_at')->pluck('order_id')->all();
        $keys = array_map(fn ($option): string => $option->key, $this->methods->allDeliveries());
        $orphan = OrderDelivery::query()->where('method_code', '!=', '')->whereNotIn('method_code', $keys)->limit(100)->pluck('order_id')->all();

        $lines = [];

        foreach (['double' => $double, 'mismatch' => $mismatch, 'unscheduled' => $unscheduled, 'method' => $orphan] as $key => $ids) {
            $lines[] = __('shipments.audit.'.$key, ['count' => count($ids), 'ids' => implode(', ', array_slice($ids, 0, 20))]);
        }

        return $lines;
    }
}
