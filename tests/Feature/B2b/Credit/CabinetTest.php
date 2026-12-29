<?php

declare(strict_types=1);

use App\Enums\CompanyRole;

beforeEach(function (): void {
    $this->travelTo('2027-03-01 12:00:00');
    creditOn();
});

it('shows the figures and the orders to pay with their dates (CR-07)', function (): void {
    $customer = makeCustomer();
    creditAccount($customer, '10000.00', 14);
    $late = placeOnCredit($customer, sellable(['base_price' => '700.00']));
    $open = placeOnCredit($customer, sellable(['base_price' => '300.00']));
    $late->forceFill(['payment_due_at' => '2027-02-10'])->save();
    pay($open, 100);
    signInCustomer($this, $customer->refresh());

    $this->get('/account')->assertOk()->assertSee('data-credit-link', false);
    $page = $this->get('/account/credit')->assertOk();
    $text = (string) preg_replace('/\s+/u', ' ', strip_tags((string) $page->getContent()));
    expect($text)->toContain('10 000', '900', '9 100', $late->number, $open->number, 'Оплатить до 10.02.2027', 'просрочено', '14 дней')
        ->and($page->getContent())->toContain('data-credit-late');

    $order = $this->get('/account/orders/'.$late->uuid)->assertOk();
    $order->assertSee('data-credit-due', false)->assertSee('10.02.2027');
});

it('is a 404 without terms or for a stranger (CR-07)', function (): void {
    $customer = makeCustomer();
    signInCustomer($this, $customer);
    $this->get('/account/credit')->assertNotFound();
    $this->get('/account')->assertDontSee('data-credit-link', false);
});

it('shows the company terms to a manager and a buyer by «Покупаю как», not to a viewer (CR-07, CO-04)', function (): void {
    companiesOn();
    $owner = makeCustomer();
    $buyer = makeCustomer(['email' => 'buyer@example.com']);
    $viewer = makeCustomer(['email' => 'viewer@example.com']);
    $company = companyOf($owner, ['name' => 'ООО «Лимит»']);
    addMember($company, $buyer);
    addMember($company, $viewer, CompanyRole::Viewer);
    creditAccount($company, '10000.00');
    $owner->forceFill(['active_company_id' => $company->id])->save();
    $buyer->forceFill(['active_company_id' => $company->id])->save();
    $bossOrder = placeOnCredit($owner->refresh(), sellable(['base_price' => '100.00']));
    $mine = placeOnCredit($buyer->refresh(), sellable(['base_price' => '200.00']));

    // The buyer sees the company figures but only the own orders.
    signInCustomer($this, $buyer->refresh());
    $this->get('/account/credit')->assertOk()->assertSee('ООО «Лимит»')->assertSee($mine->number)->assertDontSee($bossOrder->number);

    nextRequest();
    signInCustomer($this, $owner->refresh());
    $this->get('/account/credit')->assertOk()->assertSee($mine->number)->assertSee($bossOrder->number);

    nextRequest();
    signInCustomer($this, $viewer->refresh());
    $this->get('/account/credit')->assertNotFound();
});

it('keeps the page of switched off terms while something is owed (CR-07)', function (): void {
    $customer = makeCustomer();
    $account = creditAccount($customer, '5000.00');
    $order = placeOnCredit($customer, sellable(['base_price' => '700.00']));
    $account->forceFill(['is_active' => false])->save();
    signInCustomer($this, $customer->refresh());

    $this->get('/account')->assertOk()->assertSee('data-credit-link', false);
    $page = $this->get('/account/credit')->assertOk()->assertSee('Отсрочка для новых заказов выключена')->assertSee($order->number);
    expect((string) preg_replace('/\s+/u', ' ', strip_tags((string) $page->getContent())))->toContain('Доступно 0');

    pay($order, 700);
    nextRequest();
    $this->get('/account/credit')->assertNotFound();
    $this->get('/account')->assertDontSee('data-credit-link', false);
});
