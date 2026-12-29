<?php

declare(strict_types=1);

use App\Enums\CompanyRole;
use App\Models\CompanyMember;
use App\Models\CustomerCompany;
use App\Models\Order;
use App\Services\Customers\Companies\CompanyAccess;
use Illuminate\Support\Facades\DB;

/*
 * CO-03, CO-04, CO-05, CO-10: the pages «Компании», the matrix of the three roles and what each member sees.
 */

beforeEach(function (): void {
    $this->withoutVite();
    companiesOn();
    $this->owner = makeCustomer(['name' => 'Анна Руководитель', 'phone' => '+79990000001']);
    $this->buyer = makeCustomer(['name' => 'Борис Закупщик', 'phone' => '+79990000002']);
    $this->viewer = makeCustomer(['name' => 'Вера Наблюдатель']);
    $this->stranger = makeCustomer();
    $this->company = companyOf($this->owner, ['name' => 'ООО «Ромашка»']);
    addMember($this->company, $this->buyer, CompanyRole::Buyer);
    addMember($this->company, $this->viewer, CompanyRole::Viewer);
});

/** @return array{own: Order, buyers: Order, personal: Order} */
function companyOrders(object $test): array
{
    $make = function (object $customer, ?CustomerCompany $company, string $number) use ($test): Order {
        $order = Order::factory()->create(['number' => $number, 'delivery_address' => 'ул. Складская, 7', 'customer_name' => $customer->name]);
        $order->forceFill(['customer_id' => $customer->id, 'customer_company_id' => $company?->id, 'payer_snapshot' => ['company' => $company === null ? null : ['name' => $company->name, 'inn' => $company->inn, 'kpp' => null, 'ogrn' => null, 'legal_address' => 'x']]])->save();
        refreshCompany($test->company);

        return $order;
    };

    return [
        'own' => $make($test->owner, $test->company, 'Z-OWNER'),
        'buyers' => $make($test->buyer, $test->company, 'Z-BUYER'),
        'personal' => $make($test->owner, null, 'Z-PERSONAL'),
    ];
}

it('adds a second company with the checks of CA-10 and keeps the limit (CO-02, CO-03)', function (): void {
    companiesOn(['companies_per_customer' => 2]);
    signInCustomer($this, $this->owner);
    $body = ['name' => 'ИП Тестов', 'inn' => '500100732259', 'ogrn' => '304500116000157', 'legal_address' => 'Москва'];

    $this->post(route('customer.companies.store'), ['inn' => '7707083894'] + $body)->assertSessionHasErrors('inn');
    $this->post(route('customer.companies.store'), $body)->assertSessionDoesntHaveErrors();
    $this->post(route('customer.companies.store'), $body)->assertSessionHasErrors('company');

    expect(CustomerCompany::query()->where('customer_id', $this->owner->id)->count())->toBe(2)
        ->and($this->owner->refresh()->in_companies)->toBeTrue();
    $this->get(route('customer.company'))->assertOk()->assertSee('Компании')->assertSee('ИП Тестов')->assertSee('Ромашка');
});

it('gives each role its own actions and 404 to strangers (CO-04, role × action)', function (): void {
    $id = $this->company->id;
    $member = memberOf($this->company, $this->viewer)->id;
    $actions = [
        ['post', route('customer.companies.update', $id), ['name' => 'X', 'inn' => '7707083893', 'kpp' => '773601001', 'legal_address' => 'y']],
        ['post', route('customer.companies.archive', $id), []],
        ['post', route('customer.companies.destroy', $id), []],
        ['post', route('customer.companies.invite', $id), ['email' => 'new@example.com', 'role' => 'buyer']],
        ['post', route('customer.companies.notify', $id), ['notify_on_orders' => '1']],
        ['post', route('customer.companies.member', [$id, $member]), ['role' => 'buyer']],
        ['post', route('customer.companies.remove', [$id, $member]), []],
        ['post', route('customer.companies.transfer', [$id, $member]), []],
    ];

    foreach ([$this->buyer, $this->viewer] as $who) {
        signInCustomer($this, $who);
        $this->get(route('customer.companies.show', $id))->assertOk()->assertDontSee('data-invite-unverified', false);

        foreach ($actions as [$method, $url, $body]) {
            $this->{$method}($url, $body)->assertForbidden();
            nextRequest();
        }
    }

    signInCustomer($this, $this->stranger);
    $this->get(route('customer.companies.show', $id))->assertNotFound();

    foreach ($actions as [$method, $url, $body]) {
        nextRequest();
        $this->{$method}($url, $body)->assertNotFound();
    }

    expect($this->company->refresh()->name)->toBe('ООО «Ромашка»')->and($this->company->archived_at)->toBeNull()
        ->and(CompanyMember::query()->count())->toBe(3);

    // The manager may do all of them.
    signInCustomer($this, $this->owner);
    nextRequest();
    $this->post(route('customer.companies.member', [$id, $member]), ['role' => 'buyer', 'order_limit' => '1 500,50', 'sees_all_orders' => '1'])->assertSessionDoesntHaveErrors();

    expect(memberOf($this->company, $this->viewer))->role->toBe(CompanyRole::Buyer)->order_limit->toBe('1500.50')->sees_all_orders->toBeTrue();
});

it('shows members each other by name, e-mail and role only (CO-10)', function (): void {
    signInCustomer($this, $this->buyer);

    $this->get(route('customer.companies.show', $this->company->id))->assertOk()
        ->assertSee($this->owner->email)->assertSee('Руководитель')->assertSee('Вера Наблюдатель')
        ->assertDontSee('+79990000001');
});

it('limits the orders by role and answers 404 to a direct link of another order (CO-04, CO-05)', function (): void {
    $orders = companyOrders($this);
    $expect = function (object $who, array $visible, array $hidden) use ($orders): void {
        signInCustomer($this, $who);
        nextRequest();
        $page = $this->get('/account/orders')->assertOk();

        foreach ($visible as $key) {
            $page->assertSee($orders[$key]->number);
            $this->get('/account/orders/'.$orders[$key]->uuid)->assertOk();
            nextRequest();
        }

        foreach ($hidden as $key) {
            $page->assertDontSee($orders[$key]->number);
            $this->get('/account/orders/'.$orders[$key]->uuid)->assertNotFound();
            $this->get('/account/orders/'.$orders[$key]->uuid.'/blank')->assertNotFound();
            nextRequest();
        }
    };

    $expect($this->owner, ['own', 'buyers', 'personal'], []);
    $expect($this->viewer, ['own', 'buyers'], ['personal']);
    $expect($this->buyer, ['buyers'], ['own', 'personal']);
    $expect($this->stranger, [], ['own', 'buyers', 'personal']);

    // «Видит все заказы компании».
    memberOf($this->company, $this->buyer)->update(['sees_all_orders' => true]);
    $expect($this->buyer, ['buyers', 'own'], ['personal']);

    signInCustomer($this, $this->owner);
    nextRequest();
    $this->get('/account/orders/'.$orders['buyers']->uuid)->assertSee('Оформил')->assertSee('Борис Закупщик')->assertSee('ул. Складская, 7')->assertDontSee('+79990000002');
});

it('closes the company to a removed member at once, past orders stay with it (CO-04)', function (): void {
    $orders = companyOrders($this);
    signInCustomer($this, $this->owner);
    $this->post(route('customer.companies.remove', [$this->company->id, memberOf($this->company, $this->buyer)->id]))->assertSessionDoesntHaveErrors();

    signInCustomer($this, $this->buyer);
    nextRequest();
    $this->get('/account/orders')->assertOk()->assertDontSee($orders['buyers']->number);
    $this->get('/account/orders/'.$orders['buyers']->uuid)->assertNotFound();
    $this->get(route('customer.companies.show', $this->company->id))->assertNotFound();

    expect($this->buyer->refresh()->in_companies)->toBeFalse()
        ->and($orders['buyers']->refresh()->customer_company_id)->toBe($this->company->id);

    signInCustomer($this, $this->owner);
    nextRequest();
    $this->get('/account/orders/'.$orders['buyers']->uuid)->assertOk();
});

it('never leaves a company without a manager and moves the main one (CO-04)', function (): void {
    $id = $this->company->id;
    $ownerRow = memberOf($this->company, $this->owner);
    signInCustomer($this, $this->owner);

    $this->post(route('customer.companies.leave', $id))->assertSessionHasErrors('company');
    $this->post(route('customer.companies.member', [$id, $ownerRow->id]), ['role' => 'buyer'])->assertSessionHasErrors('company');
    $this->post(route('customer.companies.remove', [$id, $ownerRow->id]))->assertSessionHasErrors('company');

    $this->post(route('customer.companies.transfer', [$id, memberOf($this->company, $this->buyer)->id]))->assertSessionDoesntHaveErrors();

    expect($this->company->refresh()->customer_id)->toBe($this->buyer->id)->and(memberOf($this->company, $this->buyer)->role)->toBe(CompanyRole::Owner);

    $this->post(route('customer.companies.leave', $id))->assertSessionDoesntHaveErrors();

    expect(memberOf($this->company, $this->owner))->toBeNull()->and($this->company->refresh()->customer_id)->toBe($this->buyer->id);
});

it('passes the main manager to the earliest joined one when the column holder is demoted (CO-04)', function (): void {
    memberOf($this->company, $this->viewer)->update(['role' => CompanyRole::Owner, 'joined_at' => now()->subYear()]);
    memberOf($this->company, $this->buyer)->update(['role' => CompanyRole::Owner]);
    signInCustomer($this, $this->buyer);

    $this->post(route('customer.companies.member', [$this->company->id, memberOf($this->company, $this->owner)->id]), ['role' => 'buyer'])->assertSessionDoesntHaveErrors();

    expect($this->company->refresh()->customer_id)->toBe($this->viewer->id);
});

it('archives a company (hidden from the choice, orders stay) and deletes only one without orders (CO-03)', function (): void {
    companyOrders($this);
    signInCustomer($this, $this->owner);
    $this->post(route('customer.companies.destroy', $this->company->id))->assertSessionHasErrors('company');
    $this->post(route('customer.companies.archive', $this->company->id), ['archived' => 1])->assertSessionDoesntHaveErrors();

    expect($this->company->refresh()->archived_at)->not->toBeNull()
        ->and(app(CompanyAccess::class)->orderable($this->buyer->refresh()))->toBe([])
        ->and(Order::query()->where('customer_company_id', $this->company->id)->count())->toBe(2);
});

it('reads nothing of the members for a customer without any, once per request for a member (NF-176)', function (): void {
    $count = function (object $who): int {
        signInCustomer($this, $who);
        nextRequest();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get('/cart')->assertOk();
        $queries = array_filter(DB::getQueryLog(), fn (array $q): bool => str_contains($q['query'], 'company_members'));
        DB::disableQueryLog();

        return count($queries);
    };

    expect($count($this->stranger))->toBe(0)->and($count($this->buyer))->toBe(1);
});
