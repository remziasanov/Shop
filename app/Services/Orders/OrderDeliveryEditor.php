<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Enums\DeliveryKind;
use App\Enums\DeliveryPriceSource;
use App\Enums\OrderChangeKind;
use App\Exceptions\SalesException;
use App\Models\Order;
use App\Models\OrderDelivery;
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
use App\Services\Delivery\Regions;
use App\Services\Sales\CheckoutMethods;
use App\Services\Sales\DeliveryOption;
use App\Support\Money;

/**
 * The delivery data part of the order editor and of manual orders (DL-13): what a save writes to `order_deliveries`,
 * the «Регион и город» row of the change journal and the warning about a changed weight. The price stays the one of the
 * form; while zones are off nothing is read or written.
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
    ) {}

    /**
     * The calculated price for the positions of the plan (button «Рассчитать», manual orders without a typed price).
     */
    public function quote(DeliveryOption $option, ?Destination $destination, EditPlan $plan): DeliveryPrice
    {
        return $this->pricing->price($option, $destination, $this->parcel($plan), $plan->newItemsTotal);
    }

    public function plan(Order $order, EditData $data, EditPlan $plan, bool $creating): void
    {
        $method = array_key_exists('delivery_method', $plan->orderFields) ? $plan->orderFields['delivery_method'] : $order->delivery_method;
        $methodChanged = $creating || $method !== $order->delivery_method;

        if (! $this->features->zones()) {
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

        if ($option === null || $option->kind !== DeliveryKind::Zones) {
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

        if (! $methodChanged && ! $destinationChanged && ! $priceChanged) {
            if ($row->weight_g !== null && $parcel !== null && $row->weight_g !== $parcel->weightG) {
                $plan->warnings[] = __('delivery.editor.weight_changed', ['old' => Measure::formatWeight($row->weight_g), 'new' => Measure::formatWeight($parcel->weightG)]);
            }

            return;
        }

        $quote = $this->pricing->price($option, $destination, $parcel, $plan->newItemsTotal);

        if ($plan->promo?->freeDelivery && $quote->known()) {
            $quote = $quote->free();
        }

        // The calculated price keeps its source; a typed one is the manager's (DL-13).
        [$source, $confirmed] = match (true) {
            $quote->isManager() && $plan->deliveryPrice === 0 => [DeliveryPriceSource::Manager, false],
            $quote->source !== null && ! $quote->isManager() && $quote->price === $plan->deliveryPrice => [$quote->source, true],
            default => [DeliveryPriceSource::Manager, true],
        };

        $plan->delivery = new DeliveryPlan($option, $destination, $quote, $parcel, $source, $confirmed);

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

    public function apply(Order $order, EditPlan $plan): void
    {
        if ($plan->deliveryForgotten) {
            $this->recorder->forget($order);
        } elseif ($plan->delivery !== null) {
            $delivery = $plan->delivery;
            $this->recorder->record($order, $delivery->option, $delivery->destination, $delivery->quote, $delivery->parcel, $delivery->source, $delivery->confirmed);
        }

        // After the row is written: the confirmation stands whatever else changed in the same save.
        if ($plan->deliveryConfirmed && ! $plan->deliveryForgotten) {
            $this->recorder->confirm($order);
        }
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
