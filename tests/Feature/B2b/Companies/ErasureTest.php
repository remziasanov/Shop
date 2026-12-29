<?php

declare(strict_types=1);

use App\Enums\CompanyMemberStatus;
use App\Enums\CompanyRole;
use App\Enums\VerificationPurpose;
use App\Models\CompanyMember;
use App\Models\Customer;
use App\Models\CustomerCompany;
use App\Models\Order;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Export\CustomerOrdersExporter;
use Illuminate\Support\Facades\Mail;

/*
 * CO-10: deleting and anonymizing accounts of members.
 */

beforeEach(function (): void {
    $this->withoutVite();
    companiesOn();
    $this->owner = makeCustomer(['email' => 'anna@example.com']);
    $this->second = makeCustomer();
    $this->company = companyOf($this->owner, ['name' => 'ИП Петров', 'inn' => '500100732259']);
});

function companyOrder(object $test, Customer $who, CustomerCompany $company): Order
{
    $order = Order::factory()->create(['customer_name' => $who->name]);
    $order->forceFill(['customer_id' => $who->id, 'customer_company_id' => $company->id, 'payer_snapshot' => ['company' => ['name' => $company->name, 'inn' => $company->inn, 'kpp' => null, 'ogrn' => null, 'legal_address' => 'x']]])->save();

    return $order;
}

it('keeps the company with another manager, who becomes the main one, and the payer of the orders (CO-10)', function (): void {
    addMember($this->company, $this->second, CompanyRole::Owner);
    $order = companyOrder($this, $this->owner, $this->company);

    app(CustomerAnonymizer::class)->anonymize($this->owner);

    expect($this->company->refresh()->customer_id)->toBe($this->second->id)->and($this->company->name)->toBe('ИП Петров')
        ->and(memberOf($this->company, $this->owner))->toBeNull()
        ->and($order->refresh()->payer_snapshot['company']['inn'])->toBe('500100732259')
        ->and($order->customer_name)->toBe(CustomerAnonymizer::DELETED_NAME)
        ->and($order->customer_company_id)->toBe($this->company->id);
});

it('deletes a company without orders and archives one with them, with anonymized requisites (CO-10)', function (): void {
    $empty = companyOf($this->owner, ['name' => 'Пустая']);
    addMember($this->company, $this->second);
    $order = companyOrder($this, $this->owner, $this->company);
    $others = companyOrder($this, $this->second, $this->company);
    refreshCompany($this->company);

    app(CustomerAnonymizer::class)->anonymize($this->owner);

    expect(CustomerCompany::query()->whereKey($empty->id)->exists())->toBeFalse()
        ->and($this->company->refresh()->customer_id)->toBeNull()->and($this->company->archived_at)->not->toBeNull()
        ->and($this->company->inn)->toBe('')->and($this->company->name)->toBe('Удалённая компания')
        ->and(CompanyMember::query()->where('customer_company_id', $this->company->id)->count())->toBe(0)
        ->and($this->second->refresh()->in_companies)->toBeFalse()
        ->and($order->refresh()->payer_snapshot)->toBeNull()
        ->and($others->refresh()->payer_snapshot)->not->toBeNull();
});

it('leaves a member, and unanswered invitations from and to the account go with it', function (): void {
    addMember($this->company, $this->second);
    $invite = fn (array $attributes) => CompanyMember::factory()->create(['customer_company_id' => $this->company->id, 'customer_id' => null, 'status' => CompanyMemberStatus::Invited, ...$attributes]);
    $from = $invite(['invited_email' => 'x@example.com']);
    $from->forceFill(['invited_by_customer_id' => $this->second->id])->save();
    $to = $invite(['invited_email' => $this->second->email]);

    app(CustomerAnonymizer::class)->anonymize($this->second);

    expect(memberOf($this->company, $this->second))->toBeNull()
        ->and(CompanyMember::query()->whereKey([$from->id, $to->id])->count())->toBe(0)
        ->and($this->company->refresh()->customer_id)->toBe($this->owner->id);
});

it('keeps the company when the account row is deleted and another manager exists (NF-179)', function (): void {
    addMember($this->company, $this->second, CompanyRole::Owner);
    $this->owner->delete();

    expect($this->company->refresh()->customer_id)->toBe($this->second->id);
});

it('deletes a single company without orders as before, also while off (CA-17)', function (): void {
    companiesOn(['companies_enabled' => false]);
    app(CustomerAnonymizer::class)->anonymize($this->owner);

    expect(CustomerCompany::query()->count())->toBe(0);
});

it('asks to confirm the closing of companies before the deletion (CO-10)', function (): void {
    Mail::fake();
    addMember($this->company, $this->second);
    signInCustomer($this, $this->owner);
    $this->post('/account/security/delete');
    $code = lastSentCode(VerificationPurpose::DeleteAccount);

    $this->get('/account/security/delete')->assertSee('data-closing-companies', false)->assertSee('ИП Петров');
    $this->post('/account/security/delete/confirm', ['code' => $code])->assertSessionHasErrors('close_companies');
    expect($this->owner->refresh()->deletion_requested_at)->toBeNull();

    $this->post('/account/security/delete/confirm', ['code' => $code, 'close_companies' => '1'])->assertSessionDoesntHaveErrors();
    expect($this->owner->refresh()->deletion_requested_at)->not->toBeNull();
});

it('adds the memberships to the customer\'s data export (CO-10)', function (): void {
    $path = (string) tempnam(sys_get_temp_dir(), 'co');
    app(CustomerOrdersExporter::class)->writeXlsx($this->owner, ['from' => '', 'until' => '', 'types' => [], 'statuses' => [], 'with_items' => false, 'format' => 'xlsx'], $path);

    $zip = new ZipArchive;
    $zip->open($path);
    $xml = '';

    for ($i = 0; $i < $zip->numFiles; $i++) {
        $xml .= (string) $zip->getFromIndex($i);
    }

    $zip->close();
    @unlink($path);

    expect($xml)->toContain('ИП Петров')->toContain('Компании');
});
