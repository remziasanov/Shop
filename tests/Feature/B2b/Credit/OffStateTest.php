<?php

declare(strict_types=1);

use App\Filament\Pages\Debts;
use App\Filament\Pages\Settings\ManageB2bSettings;
use App\Filament\Pages\Settings\ManageOrderDeskSettings;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Livewire\Storefront\CheckoutForm;
use App\Models\Customer;
use App\Models\User;
use App\Services\B2b\Credit\CreditReminders;
use App\Services\B2b\Credit\CreditService;
use App\Services\Customers\Companies\CompanyAccess;
use App\Settings\B2bSettings;
use App\Settings\GeneralSettings;
use App\Settings\OrderDeskSettings;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/** The queries of a checkout page with a cart of a signed-in customer. */
function creditCheckoutQueries(object $test, Customer $customer): array
{
    $cart = companyCart($customer, sellable());
    DB::flushQueryLog();
    DB::enableQueryLog();
    $component = livewireWithCart(CheckoutForm::class, $cart);
    $log = DB::getQueryLog();
    DB::disableQueryLog();

    return [$log, $component];
}

it('adds no method and no query to the checkout while off (CR-01, NF-176)', function (): void {
    $this->travelTo('2027-03-01 12:00:00');
    $customer = makeCustomer();
    creditAccount($customer);
    creditCheckoutQueries($this, $customer);
    [$log, $component] = creditCheckoutQueries($this, $customer);

    expect(implode(' ', array_column($log, 'query')))->not->toContain('credit_accounts');
    $component->assertDontSee('отсрочкой');

    creditOn();
    [$on, $component] = creditCheckoutQueries($this, $customer);
    $component->assertSee('Оплата с отсрочкой (14 дней)');
    expect(array_values(array_filter(array_column($on, 'query'), fn (string $sql): bool => str_contains($sql, 'from "credit_accounts"') || str_contains($sql, 'from `credit_accounts`'))))->toHaveCount(1);
});

it('keeps the cabinet and the admin without the blocks while off (CR-01)', function (): void {
    $customer = makeCustomer();
    creditAccount($customer);
    signInCustomer($this, $customer);

    $this->get('/account')->assertOk()->assertDontSee('data-credit-link', false);
    $this->get('/account/credit')->assertNotFound();

    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    $this->get('/admin/debts')->assertForbidden();
    expect(Debts::canAccess())->toBeFalse();
    Livewire::test(ViewCustomer::class, ['record' => $customer->getRouteKey()])->assertActionHidden('credit_terms')->assertDontSee(__('b2b.credit.title'));
});

it('reads only the settings in the daily steps while off (NF-175)', function (): void {
    app(B2bSettings::class)->toArray();
    app(OrderDeskSettings::class)->toArray();
    app(GeneralSettings::class)->toArray();
    DB::flushQueryLog();
    DB::enableQueryLog();
    expect(app(CreditReminders::class)->remind())->toBe(0)->and(app(CreditReminders::class)->digest())->toBe(0);
    expect(DB::getQueryLog())->toBe([]);
});

it('needs the payment marks to be switched on and refuses to switch them off while on (CR-01)', function (): void {
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);

    Livewire::test(ManageB2bSettings::class)->fillForm(['credit_enabled' => true])->call('save')->assertHasFormErrors(['credit_enabled']);
    expect(app(B2bSettings::class)->refresh()->credit_enabled)->toBeFalse();

    payments();
    Livewire::test(ManageB2bSettings::class)->fillForm(['credit_enabled' => true])->call('save')->assertHasNoFormErrors();
    expect(app(B2bSettings::class)->refresh()->credit_enabled)->toBeTrue()
        ->and(app(GeneralSettings::class)->refresh()->credit_storefront)->toBeTrue()
        ->and(app(CreditService::class)->enabled())->toBeTrue();

    Livewire::test(ManageOrderDeskSettings::class)->fillForm(['payments_enabled' => false])->call('save')->assertHasFormErrors(['payments_enabled']);
    expect(app(OrderDeskSettings::class)->refresh()->payments_enabled)->toBeTrue();
});

it('does not count a company account while companies are off (CR-02, CR-09)', function (): void {
    creditOn();
    companiesOn();
    $owner = makeCustomer();
    $company = companyOf($owner);
    $account = creditAccount($company);
    refreshCompany($company);
    $owner->forceFill(['active_company_id' => $company->id])->save();
    actingCustomer($owner);

    expect(app(CreditService::class)->accountFor($owner->refresh())?->id)->toBe($account->id);

    companiesOn(['companies_enabled' => false]);
    app(CompanyAccess::class)->flush();
    expect(app(CreditService::class)->accountFor($owner->refresh()))->toBeNull();
});
