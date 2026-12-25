<?php

declare(strict_types=1);

use App\Enums\CarrierCode;
use App\Enums\CarrierService;
use App\Enums\OrderStatus;
use App\Livewire\Storefront\CheckoutDestinationForm;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Delivery\CarrierConnection;
use App\Services\Delivery\Shipments\ShipmentData;
use App\Services\Delivery\Shipments\ShipmentService;
use App\Services\Orders\OrderService;
use App\Settings\OrderDeskSettings;
use Illuminate\Support\Carbon;

/**
 * The services of {@see carrierShop()} with shipments and tracking on: the test service on the working contour, so
 * numbers reach the orders.
 *
 * @param  array<string, mixed>  $settings
 * @param  array<string, mixed>  $config  of the test service
 */
function shipmentShop(array $settings = [], array $config = []): void
{
    carrierShop();
    $desk = app(OrderDeskSettings::class);
    $desk->tracking_enabled = true;
    $desk->save();
    deliverySettings($settings + ['policy_updated' => true, 'shipments_enabled' => true, 'tracking_enabled' => true]);
    // The contour is part of the fingerprint of the check.
    deliverySettings(['fake_config' => $config + ['environment' => 'production', 'origin_region' => '77', 'origin_city' => 'Москва']]);
    app(CarrierConnection::class)->check(CarrierCode::Fake, 1);
}

/** A courier order to Samara placed at the checkout and confirmed. */
function courierOrder(?User $by = null, array $product = []): Order
{
    resetFormGuard();
    $goods = sellable($product + ['weight_g' => 1000]);
    $component = livewireWithCart(CheckoutDestinationForm::class, cartWith($goods));
    fillCheckout($component, 'door', ['address' => 'ул. Ленина, 1']);
    $component->set('destination.region', '63')->set('destination.city', 'Самара')->set('destination.postal', '443000');
    Carbon::setTestNow(now()->addSeconds(5));
    $component->call('submit')->assertHasNoErrors();
    $order = Order::query()->latest('id')->firstOrFail();

    app(OrderService::class)->changeStatus($order, OrderStatus::Confirmed, $by ?? User::factory()->admin()->create(), quiet: true);

    return $order->refresh();
}

/** @param array<string, mixed> $changes */
function shipmentData(array $changes = []): ShipmentData
{
    return new ShipmentData(...($changes + [
        'carrier' => CarrierCode::Fake, 'service' => CarrierService::Courier, 'weightG' => 1000,
        'lengthMm' => 200, 'widthMm' => 150, 'heightMm' => 100, 'declaredValue' => 100_000,
    ]));
}

function createShipment(Order $order, ?User $by = null, array $changes = []): Shipment
{
    return app(ShipmentService::class)->request($order->id, shipmentData($changes), $by ?? User::factory()->admin()->create())->refresh();
}
