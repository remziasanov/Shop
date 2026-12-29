<?php

declare(strict_types=1);

use App\Enums\CompanyMemberStatus;
use App\Enums\CompanyRole;
use App\Models\CompanyMember;
use App\Models\CustomerCompany;
use App\Services\Customers\CustomerCompanyService;
use App\Settings\B2bSettings;
use Illuminate\Support\Facades\DB;

/*
 * CO-01, CO-02: switched off (the default) the cabinet is that of CA-10, and the migration made a manager row for every
 * company. NF-173 itself is in Integrations/NothingChangedTest.
 */

beforeEach(function (): void {
    $this->withoutVite();
    $this->customer = makeCustomer();
    signInCustomer($this, $this->customer);
});

it('has no pages of companies and no «Покупаю как» while off', function (): void {
    $company = companyOf($this->customer);

    $this->get(route('customer.companies.show', $company->id))->assertNotFound();
    $this->post(route('customer.companies.store'), [])->assertNotFound();
    $this->post(route('customer.buying-as'), ['company' => $company->id])->assertNotFound();
    $this->get(route('customer.company.invitation', 'abc'))->assertNotFound();
    $this->get(route('customer.company'))->assertOk()->assertSee('Реквизиты компании')->assertDontSee('data-buying-as', false);
    $this->get('/account')->assertOk()->assertDontSee('data-buying-as', false);
});

it('creates the manager row of every company that existed before (the migration)', function (): void {
    $owner = makeCustomer();
    $id = DB::table('customer_companies')->insertGetId([
        'customer_id' => $owner->id, 'name' => 'ООО «До этапа»', 'inn' => '7707083893', 'legal_address' => 'Москва', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('company_members')->delete();

    (require database_path('migrations/2027_01_10_000009_fill_company_members.php'))->up();

    $member = CompanyMember::query()->where('customer_company_id', $id)->firstOrFail();
    expect($member->customer_id)->toBe($owner->id)->and($member->role)->toBe(CompanyRole::Owner)->and($member->status)->toBe(CompanyMemberStatus::Active);
});

it('shows and uses only the first company of a customer who had several after switching off', function (): void {
    $first = companyOf($this->customer, ['name' => 'ООО «Первая»']);
    $second = companyOf($this->customer, ['name' => 'ООО «Вторая»']);
    $foreign = companyOf(makeCustomer(), ['name' => 'ООО «Чужая»']);
    addMember($foreign, $this->customer, CompanyRole::Buyer);
    companiesOn();
    refreshCompany($first);
    $settings = app(B2bSettings::class);
    $settings->companies_enabled = false;
    $settings->save();

    $this->get(route('customer.company'))->assertOk()->assertSee('Первая')->assertDontSee('Вторая')->assertDontSee('Чужая');
    $this->post(route('customer.company.save'), ['name' => 'ООО «Новое имя»', 'inn' => '7707083893', 'kpp' => '773601001', 'legal_address' => 'Москва']);

    expect($first->refresh()->name)->toBe('ООО «Новое имя»')
        ->and($second->refresh()->name)->toBe('ООО «Вторая»')
        ->and(CustomerCompany::query()->count())->toBe(3);

    // Removing the requisites archives nothing of the others.
    app(CustomerCompanyService::class)->delete($this->customer);
    expect(CustomerCompany::query()->whereKey($second->id)->exists())->toBeTrue();
});
