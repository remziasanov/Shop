<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Enums\CarrierService;
use App\Enums\DeliveryKind;
use App\Enums\DeliveryPriceSource;
use App\Enums\OrderChangeKind;
use App\Enums\QuoteMode;
use App\Enums\ShipmentState;
use App\Exceptions\SalesException;
use App\Models\Order;
use App\Models\OrderDelivery;
use App\Models\PickupPoint;
use App\Models\Shipment;
use App\Services\Delivery\DeliveryFeatures;
use App\Services\Delivery\DeliveryPrice;
use App\Services\Delivery\DeliveryPricing;
use App\Services\Delivery\Destination;
use App\Services\Delivery\ItemMeasure;
use App\Services\Delivery\ItemMeasures;
use App\Services\Delivery\Measure;
use App\Services\Delivery\OrderDeliveryRecorder;
use App\Services\Delivery\Parcel;
use App\Services\Delivery\ParcelEstimator;
use App\Services\Delivery\PickupPointSearch;
use App\Services\Delivery\Regions;
use App\Services\Sales\CheckoutMethods;
use App\Services\Sales\DeliveryOption;
use App\Support\Money;

/**
 * The delivery data part of the order editor and of manual orders (DL-13): what a save writes to `order_deliveries`,
 * the «Регион и город» and «Пункт выдачи» rows of the change journal and the warning about a changed weight. The price
 * stays the one of the form; while zones and services are off nothing is read or written. A save never asks a delivery
 * service (it runs inside a transaction): «Рассчитать» does, before it.
 */
final class OrderDeliveryEditor
{
    public function __construct(
        private readonly DeliveryFeatures $features,
        private readonly DeliveryPricing $pricing,
        private readonly ItemMeasures $measures,
        private readonly ParcelEstimator $parcels,
        private readonly OrderDeliveryRecorder $recorder,
        private readonly CheckoutMethods $methods,
        private readonly PickupPointSearch $points,
    ) {}

    /**
     * The calculated price for the positions of the plan (button «Рассчитать», manual orders without a typed price).
     */
    public function quote(DeliveryOption $option, ?Destination $destination, EditPlan $plan): DeliveryPrice
    {
        return $this->pricing->price($option, $destination, $this->parcel($plan), $plan->newItemsTotal, null, QuoteMode::Stored);
    }

    public function plan(Order $order, EditData $data, EditPlan $plan, bool $creating): void
    {
        $method = array_key_exists('delivery_method', $plan->orderFields) ? $plan->orderFields['delivery_method'] : $order->delivery_method;
        $methodChanged = $creating || $method !== $order->delivery_method;

        if (! $creating) {
            $this->guardShipment($order, $data, $plan, $methodChanged);
        }

        if (! $this->features->addressPriced()) {
            // The row of a zones order must not outlive a change to another method.
            $plan->deliveryForgotten = ! $creating && $methodChanged;

            return;
        }

        $row = $creating ? null : OrderDelivery::query()->where('order_id', $order->id)->first();
        $option = $this->option(is_string($method) ? $method : null);

        // Confirming needs no recalculation: it also works for a renamed or removed method.
        if ($data->confirmDelivery && $row !== null && ! $row->price_confirmed && ! $methodChanged) {
            $plan->deliveryConfirmed = true;
            $plan->changes[] = new PlannedChange(OrderChangeKind::Delivery, 'delivery_confirmed', null, null, __('export.no'), __('export.yes'));
        }

        if ($option === null || $option->kind === DeliveryKind::Fixed || ! $this->features->allows($option->kind)) {
            $plan->deliveryForgotten = $row !== null && $methodChanged;

            return;
        }

        $destination = $data->destination ?? ($row === null ? null : Destination::make($row->region_code, $row->city, $row->postal_code));

        if ($destination === null) {
            if ($methodChanged) {
                throw new SalesException(__('delivery.errors.destination_required'));
            }

            return;
        }

        $destinationChanged = $row === null || $row->region_code !== $destination->regionCode
            || $row->city !== $destination->city || $row->postal_code !== $destination->postalCode;
        $priceChanged = $creating || $plan->deliveryPrice !== Money::fromRubles($order->delivery_price);
        $parcel = $this->parcel($plan);
        $point = $this->point($option, $destination, $data, $row, $methodChanged, $parcel);
        $pointChanged = $point !== null && $point->id !== $row?->pickup_point_id;

        if (! $methodChanged && ! $destinationChanged && ! $priceChanged && ! $pointChanged) {
            if ($row->weight_g !== null && $parcel !== null && $row->weight_g !== $parcel->weightG) {
                $plan->warnings[] = __('delivery.editor.weight_changed', ['old' => Measure::formatWeight($row->weight_g), 'new' => Measure::formatWeight($parcel->weightG)]);
            }

            return;
        }

        $quote = $this->pricing->price($option, $destination, $parcel, $plan->newItemsTotal, null, QuoteMode::Stored);

        if ($plan->promo?->freeDelivery && $quote->known()) {
            $quote = $quote->free();
        }

        // The calculated price keeps its source; a typed one is the manager's (DL-13).
        [$source, $confirmed] = match (true) {
            $quote->isManager() && $plan->deliveryPrice === 0 => [DeliveryPriceSource::Manager, false],
            $quote->source !== null && ! $quote->isManager() && $quote->price === $plan->deliveryPrice => [$quote->source, true],
            default => [DeliveryPriceSource::Manager, true],
        };

        $plan->delivery = new DeliveryPlan($option, $destination, $quote, $parcel, $source, $confirmed, $point);

        if ($pointChanged) {
            // PP-09: mails, PDF and exports show the point through the address of the order.
            $plan->orderFields['delivery_address'] = $this->points->addressLine($point);

            if (! $creating) {
                $plan->changes[] = new PlannedChange(OrderChangeKind::Delivery, 'pickup_point', null, null, $row?->pickup_point['address'] ?? null, $point->address);
            }
        }

        if (! $creating && $destinationChanged) {
            $plan->changes[] = new PlannedChange(
                OrderChangeKind::Delivery,
                'destination',
                null,
                null,
                $row === null ? null : $this->describe((string) $row->region_code, (string) $row->city, $row->postal_code),
                $this->describe($destination->regionCode, $destination->city, $destination->postalCode),
            );
        }
    }

    /**
     * DL-13: while a shipment is under way, the method, the place and the point of the order stay.
     *
     * @throws SalesException
     */
    private function guardShipment(Order $order, EditData $data, EditPlan $plan, bool $methodChanged): void
    {
        if (! $this->features->shipments()) {
            return;
        }

        $row = OrderDelivery::query()->where('order_id', $order->id)->first();
        $to = $data->destination;
        $moved = $methodChanged
            || (array_key_exists('delivery_address', $plan->orderFields) && $plan->orderFields['delivery_address'] !== $order->delivery_address)
            || ($row !== null && $to !== null && ($to->regionCode !== $row->region_code || $to->city !== $row->city || $to->postalCode !== $row->postal_code))
            || ($row !== null && $data->pickupPointId !== null && $data->pickupPointId !== $row->pickup_point_id);

        if ($moved && Shipment::query()->where('order_id', $order->id)->where('is_manual', false)->whereIn('state', ShipmentState::activeValues())->exists()) {
            throw new SalesException(__('shipments.errors.locked'));
        }
    }

    public function apply(Order $order, EditPlan $plan): void
    {
        if ($plan->deliveryForgotten) {
            $this->recorder->forget($order);
        } elseif ($plan->delivery !== null) {
            $delivery = $plan->delivery;
            $this->recorder->record($order, $delivery->option, $delivery->destination, $delivery->quote, $delivery->parcel, $delivery->source, $delivery->confirmed, $delivery->point);
        }

        // After the row is written: the confirmation stands whatever else changed in the same save.
        if ($plan->deliveryConfirmed && ! $plan->deliveryForgotten) {
            $this->recorder->confirm($order);
        }
    }

    /**
     * DL-13: the pickup point the save writes. A newly chosen one, or the one of the order checked again when the method
     * or the city changed; null keeps what the order has (also a point that closed meanwhile).
     *
     * @throws SalesException
     */
    private function point(DeliveryOption $option, Destination $destination, EditData $data, ?OrderDelivery $row, bool $methodChanged, ?Parcel $parcel): ?PickupPoint
    {
        $rule = $option->carrier;

        if ($rule === null || $rule->service !== CarrierService::Pickup) {
            return null;
        }

        $current = $row?->pickup_point_id;
        $moved = $methodChanged || $row === null || $row->city_key !== $destination->cityKey || $row->region_code !== $destination->regionCode;
        $id = $data->pickupPointId ?? $current;

        if (! $moved && $id === $current) {
            return null;
        }

        if ($id === null) {
            throw new SalesException(__('delivery.errors.pickup_required'));
        }

        $point = $this->points->find($id, $rule->carrier, $destination);

        if ($point === null || $this->points->unfit($point, $parcel) !== null) {
            throw new SalesException(__('delivery.errors.pickup_unavailable'));
        }

        return $point;
    }

    /** The method with this name; orders store the name, not the code. */
    private function option(?string $name): ?DeliveryOption
    {
        foreach ($this->methods->allDeliveries() as $option) {
            if ($option->name === $name) {
                return $option;
            }
        }

        return null;
    }

    private function parcel(EditPlan $plan): ?Parcel
    {
        if (! $this->features->dimensions()) {
            return null;
        }

        $lines = [];

        foreach ($plan->lines as $line) {
            $now = $this->measures->for($line->product, $line->variant);
            $item = $line->item;
            // A stored position keeps the weight of the moment of the order (WD-05).
            $lines[] = [
                'measure' => $item?->weight_g !== null && $item->length_mm !== null && $item->width_mm !== null && $item->height_mm !== null
                    ? new ItemMeasure($item->weight_g, $item->length_mm, $item->width_mm, $item->height_mm, $now->weightSource, $now->dimensionsSource)
                    : $now,
                'qty' => $line->qty,
            ];
        }

        return $this->parcels->combine($lines);
    }

    private function describe(string $region, string $city, ?string $postal): string
    {
        return implode(', ', array_filter([Regions::name($region), $city, $postal]));
    }
}
