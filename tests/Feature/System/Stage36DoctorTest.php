<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/api.php';
require_once __DIR__.'/../../Support/contracts.php';

use App\Enums\CheckStatus;
use App\Enums\CompanyRole;
use App\Models\CompanyMember;
use App\Services\System\CheckResult;
use App\Services\System\EnvironmentChecker;
use App\Settings\OrderDeskSettings;

/*
 * NF-182: the `shop:doctor` rows of stage 36 that no other test covers (webhooks: Webhooks/MaintenanceTest, the
 * exchange: Exchange/AutoImportTest, rules: Automation/RulesAdminTest).
 */

/** @return array<string, CheckResult> */
function doctorRows(): array
{
    return collect(app(EnvironmentChecker::class)->run())->keyBy('key')->all();
}

it('shows no row of the API, companies and deferred payment while they were never on (NF-173)', function (): void {
    expect(doctorRows())->not->toHaveKeys(['api_tokens', 'companies', 'credit_payments', 'price_lists']);
});

it('counts the expired and the soon expiring API tokens, without the revoked ones (NF-182, API-02)', function (): void {
    apiOn(['api_enabled' => false]);
    apiToken(null, ['expires_at' => now()->addYear()]);
    apiToken(null, ['expires_at' => now()->subDay(), 'revoked_at' => now()]);
    expect(doctorRows()['api_tokens']->status)->toBe(CheckStatus::Ok);

    apiToken(null, ['expires_at' => now()->subDay()]);
    apiToken(null, ['expires_at' => now()->addDays(13)]);
    apiToken(null, ['expires_at' => now()->addDays(15)]);
    apiToken(null, ['expires_at' => null]);
    $row = doctorRows()['api_tokens'];

    expect($row->status)->toBe(CheckStatus::Warning)->and($row->value)->toContain('истёкших токенов: 1', 'дн.: 1');
});

it('counts the companies without a manager, archived ones aside (NF-182, CO-04)', function (): void {
    companiesOn(['companies_enabled' => false]);
    $company = companyOf(makeCustomer());
    expect(doctorRows()['companies']->status)->toBe(CheckStatus::Ok);

    CompanyMember::query()->where('customer_company_id', $company->id)->where('role', CompanyRole::Owner->value)->update(['role' => CompanyRole::Buyer->value]);
    companyOf(makeCustomer(), ['archived_at' => now()]);
    CompanyMember::query()->update(['role' => CompanyRole::Buyer->value]);
    $row = doctorRows()['companies'];

    expect($row->status)->toBe(CheckStatus::Warning)->and($row->value)->toContain(': 1');
});

it('warns when deferred payment is on and the payment marks are off (NF-182, CR-01)', function (): void {
    creditOn();
    expect(doctorRows()['credit_payments']->status)->toBe(CheckStatus::Ok);

    $desk = app(OrderDeskSettings::class);
    $desk->payments_enabled = false;
    $desk->save();
    $row = doctorRows()['credit_payments'];

    expect($row->status)->toBe(CheckStatus::Warning)->and($row->hint)->toContain('Отметку оплаты');
});

it('counts an ended price list assigned to a company as well as to a customer (NF-182, CP-07)', function (): void {
    contractsOn();
    $list = contractList([], null, ['valid_until' => now()->subDays(2)->toDateString()]);
    expect(doctorRows()['price_lists']->status)->toBe(CheckStatus::Ok);

    companyOf(makeCustomer())->forceFill(['price_list_id' => $list->id])->save();

    expect(doctorRows()['price_lists']->status)->toBe(CheckStatus::Warning);
});
