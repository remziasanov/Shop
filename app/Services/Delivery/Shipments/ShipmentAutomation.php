<?php

declare(strict_types=1);

namespace App\Services\Delivery\Shipments;

use App\Enums\DeliveryState;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\ShipmentEnvironment;
use App\Enums\ShipmentState;
use App\Enums\StatusChangeSource;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Shipment;
use App\Services\Delivery\DeliveryFeatures;
use App\Services\Orders\OrderService;
use App\Settings\DeliverySettings;
use App\Settings\OrderDeskSettings;
use App\Support\Money;
use Carbon\CarbonImmutable;

/**
 * TK-07…TK-09, D-316: the two status changes tracking may make, each behind its own switch (both off): one step forward,
 * on an event received after the switch was turned on and after the last change a person made.
 */
final class ShipmentAutomation
{
    private const ACCEPTED = [DeliveryState::Accepted, DeliveryState::InTransit, DeliveryState::Arrived, DeliveryState::Courier, DeliveryState::Delivered];

    public function __construct(
        private readonly DeliveryFeatures $features,
        private readonly DeliverySettings $settings,
        private readonly OrderDeskSettings $desk,
        private readonly OrderService $orders,
    ) {}

    public function apply(Shipment $shipment): bool
    {
        if (! $this->features->autoShipped() && ! $this->features->autoCompleted()) {
            return false;
        }

        if ($shipment->state !== ShipmentState::Registered || $shipment->environment !== ShipmentEnvironment::Production) {
            return false;
        }

        $order = Order::query()->find($shipment->order_id);

        // The order still carries this parcel.
        if ($order === null || $order->type !== OrderType::Order || $shipment->tracking_number === null || $order->tracking_number !== $shipment->tracking_number) {
            return false;
        }

        if ($order->status === OrderStatus::Confirmed && $this->features->autoShipped()
            && $this->received($shipment, $order, self::ACCEPTED, $this->settings->auto_shipped_since)) {
            return $this->move($order, OrderStatus::Shipped, $shipment, DeliveryState::Accepted);
        }

        if ($order->status === OrderStatus::Shipped && $this->features->autoCompleted() && $this->completes($shipment, $order)) {
            return $this->move($order, OrderStatus::Completed, $shipment, DeliveryState::Delivered);
        }

        return false;
    }

    /** The shipments `shop:delivery` looks at again: a delay or a payment may have become due. */
    public function sweep(float $deadline): int
    {
        if (! $this->features->autoShipped() && ! $this->features->autoCompleted()) {
            return 0;
        }

        $moved = 0;

        Shipment::query()->where('state', ShipmentState::Registered->value)->where('environment', ShipmentEnvironment::Production->value)
            ->whereIn('delivery_state', array_map(fn (DeliveryState $s): string => $s->value, self::ACCEPTED))
            ->whereHas('order', fn ($query) => $query->whereIn('status', [OrderStatus::Confirmed->value, OrderStatus::Shipped->value]))
            ->chunkById(100, function ($shipments) use (&$moved, $deadline): bool {
                foreach ($shipments as $shipment) {
                    $moved += (int) $this->apply($shipment);
                }

                return microtime(true) < $deadline;
            });

        return $moved;
    }

    private function completes(Shipment $shipment, Order $order): bool
    {
        $at = $shipment->getAttribute('delivery_state_at');
        $delay = min(168, max(0, $this->settings->auto_complete_delay_hours));

        if ($shipment->delivery_state !== DeliveryState::Delivered || $at === null || $at->gt(now()->subHours($delay))) {
            return false;
        }

        if ($this->settings->auto_complete_paid_only && $this->desk->payments_enabled
            && $order->payment_status !== PaymentStatus::Paid && Money::fromRubles($order->total ?? '0') > 0) {
            return false;
        }

        return $this->received($shipment, $order, [DeliveryState::Delivered], $this->settings->auto_completed_since);
    }

    /**
     * @param  list<DeliveryState>  $states
     */
    private function received(Shipment $shipment, Order $order, array $states, ?string $since): bool
    {
        if ($since === null) {
            return false;
        }

        $from = CarbonImmutable::parse($since)->setTimezone((string) config('app.timezone'));
        $manual = OrderStatusHistory::query()->where('order_id', $order->id)->where('source', '!=', StatusChangeSource::Delivery->value)->latest('id')->first()?->created_at;

        if ($manual !== null && $manual->gt($from)) {
            $from = CarbonImmutable::instance($manual);
        }

        return $shipment->events()->reorder()->whereIn('delivery_state', array_map(fn (DeliveryState $s): string => $s->value, $states))
            ->where('created_at', '>=', $from->format('Y-m-d H:i:s'))->exists();
    }

    private function move(Order $order, OrderStatus $to, Shipment $shipment, DeliveryState $basis): bool
    {
        return $this->orders->advanceByDelivery($order, $to, __('shipments.auto_comment', ['carrier' => $shipment->carrier->label(), 'state' => $basis->label()]));
    }
}
