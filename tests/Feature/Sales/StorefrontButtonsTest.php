<?php

declare(strict_types=1);

use App\Enums\SalesMode;
use App\Settings\CatalogSettings;

beforeEach(function () {
    $this->withoutVite();
    sales(['stock_tracking' => true, 'allow_backorder' => false]);
});

it('offers «Сообщить о поступлении» and an inquiry for an out of stock product (BS-01)', function () {
    $product = sellable(['stock_qty' => 0, 'sales_mode' => SalesMode::Cart]);

    $this->get(route('product.show', $product->slug))
        ->assertOk()
        ->assertSee('data-action="notify"', false)
        ->assertDontSee('data-action="unavailable"', false)
        ->assertSee('data-action="inquiry"', false)
        ->assertDontSee('data-action="cart"', false);
});

it('shows a disabled «Нет в наличии» button and an inquiry when the requests are switched off', function () {
    $settings = app(CatalogSettings::class);
    $settings->stock_subscriptions_enabled = false;
    $settings->save();
    $product = sellable(['stock_qty' => 0, 'sales_mode' => SalesMode::Cart]);

    $this->get(route('product.show', $product->slug))
        ->assertOk()
        ->assertSee('data-action="unavailable"', false)
        ->assertSee('data-action="inquiry"', false)
        ->assertDontSee('data-action="cart"', false);
});

it('shows «Заказать (под заказ)» with backorder', function () {
    sales(['allow_backorder' => true]);
    $product = sellable(['stock_qty' => 0, 'sales_mode' => SalesMode::Both]);

    $this->get(route('product.show', $product->slug))
        ->assertSee('Заказать (под заказ)')
        ->assertDontSee('data-action="reservation"', false);
});

it('shows normal buttons when in stock', function () {
    $product = sellable(['stock_qty' => 3, 'sales_mode' => SalesMode::Both]);

    $this->get(route('product.show', $product->slug))
        ->assertSee('data-action="cart"', false)
        ->assertSee('data-action="reservation"', false);
});
