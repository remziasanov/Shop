<?php

declare(strict_types=1);

use App\Enums\CompanyRole;
use App\Enums\CreditDueFrom;
use App\Enums\OrderStatus;
use App\Exceptions\SalesException;
use App\Livewire\Storefront\CheckoutForm;
use App\Models\Order;
use App\Services\Access\ViewerContext;
use App\Services\B2b\Credit\CreditService;
use App\Services\Orders\OrderService;
use Illuminate\Support\Facades\Auth;

beforeEach(function (): void {
    $this->travelTo('2027-03-01 12:00:00');
    creditOn();
});

it('places an order up to the limit and not a kopeck above (CR-04)', function (): void {
    $customer = makeCustomer();
    $account = creditAccount($customer, '3000.00', 30);
    $product = sellable(['base_price' => '1000.00', 'stock_qty' => 100]);
    $order = placeOnCredit($customer, $product, 3);

    expect($order->credit_account_id)->toBe($account->id)
        ->and($order->credit_term_days)->toBe(30)
        ->and($order->payment_due_at)->toBeNull()
        ->and($order->payment_method)->toBe('Оплата с отсрочкой (30 дней)')
        ->and($order->status)->toBe(OrderStatus::New);

    expect(fn () => placeOnCredit($customer, sellable(['base_price' => '0.01'])))->toThrow(SalesException::class, 'Доступно по отсрочке: 0');
    expect(Order::query()->count())->toBe(1)->and($product->refresh()->stock_qty)->toBe(97);

    // Paid: the limit is free again.
    pay($order, 1000);
    placeOnCredit($customer, sellable(['base_price' => '1000.00']));
    expect(creditFigures($account)->debt)->toBe(300000);
});

it('hides the method with the reason and refuses a direct request (CR-04, CR-09)', function (): void {
    $customer = makeCustomer();
    $account = creditAccount($customer, '1500.00');
    $product = sellable(['base_price' => '1000.00']);

    $page = fn () => livewireWithCart(CheckoutForm::class, companyCart($customer, $product, 2));
    $page()->assertDontSee('Оплата с отсрочкой (14 дней)')->assertSee('Доступно по отсрочке: 1');

    $account->forceFill(['credit_limit' => '100000.00', 'is_active' => false])->save();
    $page()->assertDontSee('отсрочк');
    expect(fn () => placeOnCredit($customer, sellable()))->toThrow(SalesException::class);

    // Overdue debt blocks while the setting is on.
    $account->forceFill(['is_active' => true])->save();
    $old = placeOnCredit($customer, sellable(['base_price' => '100.00']));
    $old->forceFill(['payment_due_at' => '2027-02-01'])->save();
    $page()->assertSee('есть просроченная оплата');
    expect(fn () => placeOnCredit($customer, sellable()))->toThrow(SalesException::class, 'просроченная');

    creditOn(['credit_block_overdue' => false]);
    $page()->assertSee('Оплата с отсрочкой (14 дней)');
});

it('offers nothing to a guest or a customer without terms and refuses a direct request', function (): void {
    $customer = makeCustomer();
    livewireWithCart(CheckoutForm::class, companyCart($customer, sellable()))->assertDontSee('отсрочк');
    expect(fn () => placeOnCredit($customer, sellable()))->toThrow(SalesException::class);

    Auth::guard('customer')->logout();
    app(ViewerContext::class)->beginRequest();
    expect(fn () => app(OrderService::class)->createFromCart(cartWith(sellable()), creditCheckoutData()))->toThrow(SalesException::class);
});

it('places through the checkout form', function (): void {
    $customer = makeCustomer();
    creditAccount($customer, '5000.00');
    resetFormGuard();
    $component = fillCheckout(livewireWithCart(CheckoutForm::class, companyCart($customer, sellable())), overrides: ['payment' => '@credit']);
    $this->travel(10)->seconds();
    $component->call('submit')->assertHasNoErrors();

    expect(Order::query()->sole()->credit_account_id)->not->toBeNull();
});

it('runs the term from the completion or from the placing, and new terms leave placed orders alone (CR-05)', function (): void {
    $customer = makeCustomer();
    $account = creditAccount($customer, '100000.00', 10);
    $completed = placeOnCredit($customer, sellable());
    $account->forceFill(['term_days' => 60])->save();

    $this->travelTo('2027-03-05 09:00:00');
    $admin = editAdmin();
    app(OrderService::class)->changeStatus($completed, OrderStatus::Confirmed, $admin);
    expect($completed->refresh()->payment_due_at)->toBeNull();
    app(OrderService::class)->changeStatus($completed, OrderStatus::Ready, $admin);
    app(OrderService::class)->changeStatus($completed, OrderStatus::Completed, $admin);
    expect($completed->refresh()->payment_due_at->toDateString())->toBe('2027-03-15');

    creditOn(['credit_due_from' => CreditDueFrom::Created]);
    $created = placeOnCredit($customer, sellable());
    expect($created->payment_due_at->toDateString())->toBe('2027-05-04');
});

it('buys for a company on the company terms; a viewer cannot (CR-02, CO-04)', function (): void {
    companiesOn();
    $owner = makeCustomer();
    $buyer = makeCustomer(['email' => 'buyer@example.com']);
    $viewer = makeCustomer(['email' => 'viewer@example.com']);
    $company = companyOf($owner);
    addMember($company, $buyer);
    addMember($company, $viewer, CompanyRole::Viewer);
    $account = creditAccount($company, '5000.00');
    creditAccount($buyer, '999999.00');
    foreach ([$buyer, $viewer] as $member) {
        $member->forceFill(['active_company_id' => $company->id])->save();
    }

    $order = placeOnCredit($buyer->refresh(), sellable());
    expect($order->credit_account_id)->toBe($account->id)->and($order->customer_company_id)->toBe($company->id);

    // A viewer cannot act for the company, so the company account is not theirs.
    actingCustomer($viewer);
    expect(app(CreditService::class)->accountFor($viewer->refresh()))->toBeNull();
});
