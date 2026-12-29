<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/a11y.php';
require_once __DIR__.'/../../Support/contracts.php';
require_once __DIR__.'/../../Support/telegram_miniapp.php';

use App\Models\TelegramAccount;
use Tests\Support\A11yDom;

/*
 * NF-181: the elements stage 36 adds to the storefront for a buyer with contract prices and deferred payment pass the
 * accessibility linters, in the site and in the Telegram mode. The pages of companies and of the quick order are linted
 * in B2b/Companies/PageTest and B2b/QuickOrder/PageTest; TH-06 (Themes/StorefrontTokenLintTest) and the template linter
 * (BladeLintTest) read every template under storefront, components and livewire, these included.
 */

beforeEach(function (): void {
    $this->withoutVite();
    $this->travelTo('2027-03-01 12:00:00');
    creditOn();
    contractsOn();
    sales(['stock_tracking' => false, 'min_order_amount' => 0]);
});

it('has no markup problems with contract prices and deferred payment (NF-181, CP-09, CR-07)', function (bool $telegram): void {
    $customer = makeCustomer();
    $product = sellable(['slug' => 'lampa', 'name' => 'Лампа']);
    contractList([[$product, 1, '512.34']], $customer);
    creditAccount($customer, '2000.00');
    // A debt close to the limit: the checkout both lists the orders to pay and, with a dear cart, refuses the method.
    placeOnCredit($customer, $product);
    signInCustomer($this, $customer->refresh());

    if ($telegram) {
        $this->withSession(tgSession(TelegramAccount::factory()->create(['telegram_user_id' => 777, 'customer_id' => $customer->id, 'customer_auth_version' => $customer->auth_version])));
    }

    $this->post('/cart/add', ['product_id' => $product->id, 'qty' => 1]);
    $pages = [
        '/product/lampa' => 'Цена по договору',
        '/cart' => 'Цена по договору',
        '/checkout' => 'отсрочкой',
        '/account' => 'data-credit-link',
        '/account/credit' => 'Отсрочка платежа',
        '/account/contract-prices' => '512,34',
    ];

    foreach ($pages as $url => $expected) {
        nextRequest();
        $page = (string) $this->get($url)->assertOk()->getContent();
        expect(A11yDom::lint($page))->toBe([], $url)->and($page)->toContain($expected);
    }

    nextRequest();
    $this->post('/cart/add', ['product_id' => $product->id, 'qty' => 5]);
    nextRequest();
    $page = (string) $this->get('/checkout')->assertOk()->getContent();

    expect(A11yDom::lint($page))->toBe([]);
})->with(['site' => false, 'telegram' => true]);
