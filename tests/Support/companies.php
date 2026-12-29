<?php

declare(strict_types=1);

use App\Enums\CompanyMemberStatus;
use App\Enums\CompanyRole;
use App\Models\Cart;
use App\Models\CompanyMember;
use App\Models\Customer;
use App\Models\CustomerCompany;
use App\Models\Order;
use App\Models\Product;
use App\Services\Access\ViewerContext;
use App\Services\Cart\CartService;
use App\Services\Customers\Companies\CompanyAccess;
use App\Services\Orders\OrderService;
use App\Settings\B2bSettings;
use Illuminate\Support\Facades\Auth;

/**
 * Switches companies on (CO-01) with other settings of TZ 46.10.
 *
 * @param  array<string, mixed>  $settings
 */
function companiesOn(array $settings = []): B2bSettings
{
    $b2b = app(B2bSettings::class);
    $b2b->companies_enabled = true;
    $b2b->companies_seen = true;

    foreach ($settings as $key => $value) {
        $b2b->{$key} = $value;
    }

    $b2b->save();

    return $b2b;
}

/** A company whose main manager is `$owner` (the model hook adds the manager row). */
function companyOf(Customer $owner, array $attributes = []): CustomerCompany
{
    return CustomerCompany::factory()->create(['customer_id' => $owner->id, ...$attributes]);
}

/** Adds an active member and keeps the «in companies» marks right. */
function addMember(CustomerCompany $company, Customer $customer, CompanyRole $role = CompanyRole::Buyer, array $attributes = []): CompanyMember
{
    $member = CompanyMember::factory()->create([
        'customer_company_id' => $company->id, 'customer_id' => $customer->id, 'role' => $role,
        'status' => CompanyMemberStatus::Active, ...$attributes,
    ]);
    refreshCompany($company);

    return $member;
}

function refreshCompany(CustomerCompany $company): void
{
    app(CompanyAccess::class)->refreshCompany($company->id);
}

function memberOf(CustomerCompany $company, Customer $customer): ?CompanyMember
{
    return CompanyMember::query()->where('customer_company_id', $company->id)->where('customer_id', $customer->id)->first();
}

/** A signed-in storefront request of the customer, for the services (no HTTP round trip). */
function actingCustomer(Customer $customer): void
{
    Auth::guard('customer')->setUser($customer->refresh());
    request()->setLaravelSession(app('session.store'));
    app(ViewerContext::class)->actingAs(null);
    app(ViewerContext::class)->beginRequest();
}

/**
 * The cart of the signed-in customer with `$qty` of the product.
 */
function companyCart(Customer $customer, Product $product, int $qty = 1): Cart
{
    actingCustomer($customer);
    $cart = app(CartService::class)->getOrCreate(request());
    app(CartService::class)->add($cart, $product, $qty);

    return $cart;
}

/** Places the order of the customer's cart as {@see CheckoutData} of the sales tests. */
function placeForCustomer(Customer $customer, Product $product, int $qty = 1): Order
{
    $cart = companyCart($customer, $product, $qty);

    return app(OrderService::class)->createFromCart($cart, checkoutData());
}
