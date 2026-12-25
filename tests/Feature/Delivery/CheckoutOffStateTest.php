<?php

declare(strict_types=1);

use App\Enums\SalesMode;
use App\Models\Category;
use App\Models\Product;

/*
 * NF-126: with everything of TZ section 42 off, the checkout page is byte for byte what it was before stage 32.
 *
 * The fixture was rendered by this very test on the tree before the stage (origin/main, 011522b) with
 * UPDATE_CHECKOUT_FIXTURE=1. A later, deliberate change of the checkout page renews it the same way; review the diff of
 * the fixture then. Only values that differ between two runs are normalised (component ids, the signed snapshot, random
 * element ids); of the snapshot the component name and the property names are kept, so a new property fails the test.
 * Not covered: a signed-in customer and the Telegram mode (the test in CheckoutDeliveryTest compares those parts of the
 * state on the current tree only).
 */

const CHECKOUT_FIXTURE = __DIR__.'/../../fixtures/checkout-before-delivery.html';

it('renders the checkout page of before the stage while everything is off (NF-126)', function (): void {
    $this->withoutVite();
    $this->travelTo('2026-12-25 12:00:00');
    sales(['min_order_amount' => 0]);
    $product = Product::factory()->inCategory(Category::factory()->create(['name' => 'Категория', 'slug' => 'kategoriya']))->create([
        'name' => 'Товар', 'slug' => 'tovar', 'sku' => 'OFF-1', 'brand' => null, 'base_price' => '1000.00', 'stock_qty' => 10,
        'reserved_qty' => 0, 'sales_mode' => SalesMode::Both,
    ]);
    $cart = cartWith($product);

    $page = (string) $this->withCookie('cart', $cart->token)->get('/checkout')->assertOk()->getContent();
    $html = substr($page, (int) strpos($page, '<main'), (int) strrpos($page, '</main>') - (int) strpos($page, '<main'));

    $states = [];
    $html = (string) preg_replace_callback('/wire:snapshot="([^"]*)"/', function (array $match) use (&$states): string {
        $snapshot = json_decode(html_entity_decode($match[1], ENT_QUOTES), true);
        $states[] = $snapshot['memo']['name'].': '.implode(',', array_keys($snapshot['data']));

        return 'wire:snapshot=""';
    }, $html);
    $html = (string) preg_replace(
        ['/wire:(id|effects)="[^"]*"/', '/promo-input-\w+/', '/lw(-\d+)+/', '/eyJpdiI6[\w=+\/]+/', '/(name="_token" value=)"[^"]*"/'],
        ['wire:$1=""', 'promo-input', 'lw', 'token', '$1""'],
        $html,
    );
    $html .= "\n".implode("\n", $states)."\n";

    if (getenv('UPDATE_CHECKOUT_FIXTURE') === '1') {
        file_put_contents(CHECKOUT_FIXTURE, $html);
    }

    // Livewire builds loop keys from a per-process counter and the view path, so the same page renders other
    // keys after other tests ran in this process (lw-global-search.field.input-35): compare them as one token.
    $keys = fn (string $text): string => (string) preg_replace('/wire:key="lw[^"]*"/', 'wire:key="lw"', $text);

    expect($html)->toContain('data-total', 'storefront.checkout-form: ')
        ->and($keys($html))->toBe($keys((string) file_get_contents(CHECKOUT_FIXTURE)));
});
