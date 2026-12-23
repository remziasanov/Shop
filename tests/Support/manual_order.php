<?php

declare(strict_types=1);

use App\Enums\ConsentSource;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Orders\EditItem;
use App\Services\Orders\ManualOrderData;
use App\Services\Orders\OrderEditor;
use App\Settings\OrderDeskSettings;
use Illuminate\Support\Str;

/**
 * «Заказ вручную» on, with the given settings of the section on top.
 *
 * @param  array<string, mixed>  $values
 */
function manualOrders(array $values = []): OrderDeskSettings
{
    $settings = app(OrderDeskSettings::class);

    foreach (['manual_order_enabled' => true, ...$values] as $key => $value) {
        $settings->{$key} = $value;
    }

    $settings->save();

    return $settings;
}

/**
 * A position of the form; the price is kopecks, null = the price list.
 */
function manualItem(Product|ProductVariant $unit, int $qty = 1, ?int $price = null): EditItem
{
    return $unit instanceof ProductVariant
        ? new EditItem(null, $unit->product_id, $unit->id, $qty, $price)
        : new EditItem(null, $unit->id, null, $qty, $price);
}

/**
 * A valid form of a new buyer with pickup.
 *
 * @param  list<EditItem>  $items
 * @param  array<string, mixed>  $changes  constructor argument name => value
 */
function manualData(array $items, array $changes = []): ManualOrderData
{
    return (new ManualOrderData(
        uuid: (string) Str::uuid(),
        items: $items,
        customerName: 'Иван Тестов',
        customerPhone: '8 (900) 123-45-67',
        customerEmail: 'ivan@example.com',
        deliveryMethod: 'samovyvoz',
        source: 'Телефон',
        consent: true,
        consentSource: ConsentSource::Verbal,
    ))->with($changes);
}

function createManual(ManualOrderData $data, ?User $actor = null): Order
{
    return app(OrderEditor::class)->createManual($data, $actor ?? User::factory()->admin()->create());
}
