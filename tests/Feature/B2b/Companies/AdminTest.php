<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Enums\CompanyMemberStatus;
use App\Enums\CompanyRole;
use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Companies\Pages\ListCompanies;
use App\Filament\Resources\Companies\Pages\ViewCompany;
use App\Filament\Resources\Companies\RelationManagers\MembersRelationManager;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Models\AdminAuditEntry;
use App\Models\CompanyMember;
use App\Models\CustomerCompany;
use App\Models\CustomerGroup;
use App\Models\Order;
use App\Models\User;
use App\Exceptions\CompanyException;
use App\Services\Customers\Companies\CompanyAdminService;
use App\Services\B2b\PriceLists\PriceListService;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;

/*
 * CO-09: the admin section «Компании», the rights companies.view / companies.update and the price list of a company.
 */

beforeEach(function (): void {
    companiesOn();
    contractsOn();
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
    $this->owner = makeCustomer(['name' => 'Анна']);
    $this->company = companyOf($this->owner, ['name' => 'ООО «Ромашка»', 'inn' => '7707083893']);
});

function viewCompany(object $test): object
{
    return Livewire::test(ViewCompany::class, ['record' => $test->company->id]);
}

function membersOf(object $test): object
{
    return Livewire::test(MembersRelationManager::class, ['ownerRecord' => $test->company, 'pageClass' => ViewCompany::class]);
}

it('is absent until companies were switched on and needs the rights (NF-174)', function (): void {
    companiesOn(['companies_enabled' => false, 'companies_seen' => false]);
    expect(CompanyResource::canViewAny())->toBeFalse();

    companiesOn();
    expect(CompanyResource::canViewAny())->toBeTrue();
    $this->actingAs(User::factory()->manager()->create());
    expect(CompanyResource::canViewAny())->toBeFalse();
});

it('shows the companies with their managers and warns about an INN of another customer (CO-03)', function (): void {
    companyOf(makeCustomer(), ['name' => 'ООО «Другая»', 'inn' => '7707083893']);

    Livewire::test(ListCompanies::class)->assertSee('Ромашка')->assertSee('Анна');
    viewCompany($this)->assertSee('ИНН встречается у других покупателей');
});

it('edits, blocks and pins the group, journalling each change (CO-06, CO-09)', function (): void {
    $group = CustomerGroup::factory()->create(['name' => 'Дилер']);
    viewCompany($this)->callAction('requisites', ['name' => 'ООО «Новая»', 'inn' => '7707083893', 'kpp' => '773601001', 'ogrn' => '', 'legal_address' => 'Москва'])->assertHasNoActionErrors();
    viewCompany($this)->callAction('group', ['group_id' => $group->id]);
    viewCompany($this)->callAction('block', ['reason' => 'долг']);

    expect($this->company->refresh())->name->toBe('ООО «Новая»')->customer_group_id->toBe($group->id)->is_blocked->toBeTrue()->blocked_reason->toBe('долг')
        ->and($this->owner->refresh()->in_companies)->toBeTrue()
        ->and(AdminAuditEntry::query()->pluck('action')->all())->toContain(AuditAction::CompanyBlocked->value, AuditAction::CompanyUpdated->value);

    viewCompany($this)->callAction('unblock');
    expect($this->company->refresh()->is_blocked)->toBeFalse();
});

it('assigns the price list to a company and counts it when the list is deleted (CP-02, CP-08)', function (): void {
    $list = contractList();
    viewCompany($this)->callAction('assign_price_list', ['price_list_id' => $list->id]);

    expect($this->company->refresh()->price_list_id)->toBe($list->id)->and($list->assignments())->toBe(1)
        ->and($this->owner->refresh()->in_companies)->toBeTrue();

    companiesOn(['companies_enabled' => false]);
    viewCompany($this)->assertActionHidden('assign_price_list');
});

it('adds, changes, approves and removes members with the rule of the last manager (CO-04, CO-09)', function (): void {
    $buyer = makeCustomer();
    membersOf($this)->callTableAction('add_member', null, ['customer_id' => $buyer->id, 'role' => 'buyer']);
    $row = memberOf($this->company, $buyer);

    expect($row->role)->toBe(CompanyRole::Buyer)->and($buyer->refresh()->in_companies)->toBeTrue();

    membersOf($this)->callTableAction('edit_member', $row, ['role' => 'viewer', 'order_limit' => '100', 'sees_all_orders' => true]);
    expect($row->refresh())->role->toBe(CompanyRole::Viewer)->order_limit->toBe('100.00');

    $row->update(['status' => CompanyMemberStatus::PendingApproval]);
    membersOf($this)->callTableAction('approve', $row);
    expect($row->refresh()->status)->toBe(CompanyMemberStatus::Active);

    membersOf($this)->callTableAction('remove', memberOf($this->company, $this->owner));
    expect(memberOf($this->company, $this->owner))->not->toBeNull();

    membersOf($this)->callTableAction('remove', $row);
    expect(CompanyMember::query()->count())->toBe(1);
});

it('shows the company in the order list with a filter and on the customer card (CO-09)', function (): void {
    $order = Order::factory()->create();
    $order->forceFill(['customer_company_id' => $this->company->id, 'payer_snapshot' => ['company' => ['name' => 'ООО «Ромашка»', 'inn' => '1', 'kpp' => null, 'ogrn' => null, 'legal_address' => 'x']]])->save();
    $plain = Order::factory()->create();

    Livewire::test(ListOrders::class)->assertSee('Ромашка')
        ->filterTable('company', $this->company->id)->assertCanSeeTableRecords([$order])->assertCanNotSeeTableRecords([$plain]);
    Livewire::test(ViewCustomer::class, ['record' => $this->owner->uuid])->assertSee('ООО «Ромашка» — Руководитель');
});

it('keeps the price list assignment behind price_lists.assign (RB-11)', function (): void {
    expect(fn () => app(PriceListService::class)->assignCompany(User::factory()->manager()->create(), $this->company->id, null))
        ->toThrow(AuthorizationException::class);
});

it('adds members only with customers.view, and searches literally (RB-05, CO-09)', function (): void {
    makeCustomer(['name' => 'Пётр 100%', 'email' => 'percent@example.com']);
    makeCustomer(['name' => 'Иван Сотый', 'email' => 'plain@example.com']);

    $this->actingAs(staffWith(['companies.view', 'companies.update']));
    membersOf($this)->assertTableActionHidden('add_member');

    $this->actingAs(staffWith(['companies.view', 'companies.update', 'customers.view']));
    $page = membersOf($this)->assertTableActionVisible('add_member')->mountTableAction('add_member');
    $select = $page->instance()->getSchema('mountedActionSchema0')->getComponent('customer_id');

    expect(array_values($select->getSearchResults('%')))->toBe(['Пётр 100% · percent@example.com'])
        ->and($select->getSearchResults('_'))->toBe([])
        ->and($select->getSearchResults('plain@'))->toHaveCount(1);
});

it('offers the company filter of the order list only with companies.view, searched with a limit (CO-09)', function (): void {
    $order = Order::factory()->create();
    $order->forceFill(['customer_company_id' => $this->company->id])->save();
    $plain = Order::factory()->create();

    $this->actingAs(staffWith(['orders.view']));
    Livewire::test(ListOrders::class)->assertTableFilterHidden('company')
        ->set('tableFilters.company.value', $this->company->id)->assertCanSeeTableRecords([$order, $plain]);

    CustomerCompany::factory()->count(55)->create(['customer_id' => null]);
    $this->actingAs(staffWith(['orders.view', 'companies.view']));
    $filter = Livewire::test(ListOrders::class)->assertTableFilterVisible('company')->instance()->getTable()->getFilter('company');

    expect($filter->getOptions())->toBe([])
        ->and($filter->getSearchResultsUsingCallback()('Ромашка'))->toBe([$this->company->id => 'ООО «Ромашка»'])
        ->and($filter->getSearchResultsUsingCallback()(''))->toHaveCount(50)
        ->and($filter->getSearchResultsUsingCallback()('%'))->toBe([])
        ->and($filter->getOptionLabelUsingCallback()($this->company->id))->toBe('ООО «Ромашка»');
});

it('returns a company from the archive with the right, journalled, and never a closed one (CO-03, CO-09)', function (): void {
    companiesOn();
    $owner = makeCustomer();
    $company = companyOf($owner, ['name' => 'ООО «В архиве»']);
    $company->forceFill(['archived_at' => now()])->save();
    $closed = companyOf(makeCustomer());
    $closed->forceFill(['archived_at' => now(), 'customer_id' => null])->save();
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(ViewCompany::class, ['record' => $company->getRouteKey()])->callAction('restore')->assertHasNoActionErrors();
    Livewire::test(ViewCompany::class, ['record' => $closed->getRouteKey()])->assertActionHidden('restore');

    expect($company->refresh()->archived_at)->toBeNull()
        ->and(AdminAuditEntry::query()->where('action', AuditAction::CompanyUpdated->value)->sole()->data['fields'])->toBe(['archived_at'])
        ->and(fn () => app(CompanyAdminService::class)->restore(staffWith(['companies.view']), $company->id))->toThrow(AuthorizationException::class)
        ->and(fn () => app(CompanyAdminService::class)->restore(User::factory()->admin()->create(), $closed->id))->toThrow(CompanyException::class);
});

it('does not restore above the limit of companies of the main manager (CO-02)', function (): void {
    companiesOn(['companies_per_customer' => 1]);
    $owner = makeCustomer();
    $archived = companyOf($owner);
    $archived->forceFill(['archived_at' => now()])->save();
    companyOf($owner);

    expect(fn () => app(CompanyAdminService::class)->restore(User::factory()->admin()->create(), $archived->id))->toThrow(CompanyException::class);
    expect($archived->refresh()->archived_at)->not->toBeNull();
});
