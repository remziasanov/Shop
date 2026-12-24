<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/order_edit.php';

use App\Models\Order;
use App\Services\Orders\OrderEditor;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * OE-11: without `orders.edit_prices` a «Цена по запросу» product cannot be added, whatever amount the request carries
 * (a price equal to the stored base price used to be taken as the price list price).
 */
beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
});

it('refuses a «Цена по запросу» position sent with the stored base price by staff without orders.edit_prices', function (?int $price): void {
    $order = editableOrder([[sellable(), 1]]);
    $onRequest = sellable(['price_on_request' => true, 'base_price' => '1000.00']);
    $actor = staffWith(['orders.view', 'orders.update', 'orders.edit_items']);

    $data = addItem(editData($order), $onRequest, 1, $price);

    expect(fn () => app(OrderEditor::class)->preview($order->id, $data, $actor))->toThrow(AuthorizationException::class)
        ->and(fn () => saveEdit($order, $data, $actor))->toThrow(AuthorizationException::class)
        ->and(Order::query()->find($order->id)->items()->count())->toBe(1);
})->with(['the stored base price' => 100_000, 'no price' => null, 'another price' => 5_000]);

it('still lets staff with orders.edit_prices type the price', function (): void {
    $order = editableOrder([[sellable(), 1]]);
    $onRequest = sellable(['price_on_request' => true, 'base_price' => '1000.00']);

    saveEdit($order, addItem(editData($order), $onRequest, 1, 100_000), editAdmin());

    expect($order->items()->count())->toBe(2);
});
