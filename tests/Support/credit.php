<?php

declare(strict_types=1);

require_once __DIR__.'/payments.php';

use App\Models\CreditAccount;
use App\Models\Customer;
use App\Models\CustomerCompany;
use App\Models\Order;
use App\Models\Product;
use App\Services\B2b\Credit\CreditFigures;
use App\Services\B2b\Credit\CreditService;
use App\Services\Orders\CheckoutData;
use App\Services\Orders\OrderService;
use App\Settings\B2bSettings;

/**
 * «Отметка оплаты» and «Отсрочка платежа» on, with other settings of TZ 46.10.
 *
 * @param  array<string, mixed>  $settings
 */
function creditOn(array $settings = []): B2bSettings
{
    payments();
    $b2b = app(B2bSettings::class);
    $b2b->credit_enabled = true;

    foreach ($settings as $key => $value) {
        $b2b->{$key} = $value;
    }

    $b2b->save();

    return $b2b;
}

function creditAccount(Customer|CustomerCompany $owner, string $limit = '10000.00', int $term = 14, bool $active = true): CreditAccount
{
    $account = new CreditAccount;
    $account->forceFill([
        $owner instanceof Customer ? 'customer_id' : 'customer_company_id' => $owner->id,
        'credit_limit' => $limit, 'term_days' => $term, 'is_active' => $active,
    ])->save();

    if ($owner instanceof CustomerCompany) {
        refreshCompany($owner);
    }

    return $account;
}

function creditCheckoutData(): CheckoutData
{
    return new CheckoutData(...array_merge(get_object_vars(checkoutData()), ['paymentKey' => CreditService::KEY]));
}

/** A checkout of the signed-in customer paid with deferred payment. */
function placeOnCredit(Customer $customer, Product $product, int $qty = 1): Order
{
    $cart = companyCart($customer, $product, $qty);
    // A refused attempt leaves its row in the cart.
    $cart->items()->where('product_id', '!=', $product->id)->delete();

    return app(OrderService::class)->createFromCart($cart, creditCheckoutData());
}

function creditFigures(CreditAccount $account): CreditFigures
{
    return app(CreditService::class)->figures($account);
}
