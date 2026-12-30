<?php

declare(strict_types=1);

use App\Enums\CompanyMemberStatus;
use App\Enums\CompanyRole;
use App\Enums\VerificationPurpose;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Jobs\AnonymizeCompanyPayers;
use App\Models\CompanyMember;
use App\Models\Customer;
use App\Models\CustomerCompany;
use App\Models\Order;
use App\Models\User;
use App\Services\Customers\Companies\CompanyAccountErasure;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Customers\CustomerRetentionService;
use App\Services\Export\CustomerOrdersExporter;
use App\Services\Export\OrderPdfRenderer;
use App\Services\Integrations\OrderPayload;
use App\Settings\IntegrationSettings;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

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
        ->and(Arr::sortRecursive($others->refresh()->payer_snapshot['company']))->toBe(['inn' => '', 'kpp' => null, 'legal_address' => '', 'name' => 'Удалённая компания', 'ogrn' => null]);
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

it('anonymizes the requisites of a closed company in the orders of other members (CO-10)', function (): void {
    $anna = makeCustomer(['name' => 'Анна Петрова']);
    $company = companyOf($anna, ['name' => 'ИП Петрова Анна', 'inn' => '500100732259', 'legal_address' => 'г. Тестоград, ул. Личная, 7']);
    addMember($company, $this->second);
    sales(['stock_tracking' => false, 'min_order_amount' => 0]);
    $this->second->forceFill(['active_company_id' => $company->id])->save();
    $order = placeForCustomer($this->second->refresh(), sellable());
    $order->forceFill(['payer_snapshot' => [...$order->payer_snapshot, 'kept' => 'yes']])->save();
    $trashed = companyOrder($this, $this->second, $company);
    $trashed->delete();
    $total = $order->total;
    expect($order->companyName())->toBe('ИП Петрова Анна');

    app(CustomerAnonymizer::class)->anonymize($anna);
    $integrations = app(IntegrationSettings::class);
    $integrations->integrations_policy_ack = true;
    $integrations->save();

    $blank = ['name' => 'Удалённая компания', 'inn' => '', 'kpp' => null, 'ogrn' => null, 'legal_address' => ''];
    $order->refresh();
    expect(Arr::sortRecursive($order->payer_snapshot))->toBe(Arr::sortRecursive(['company' => $blank, 'kept' => 'yes']))
        ->and($order->total)->toBe($total)->and($order->customer_company_id)->toBe($company->id)
        ->and($order->customer_name)->toBe('Иван Тестов')
        ->and($order->companyName())->toBe('Удалённая компания')
        ->and(Arr::sortRecursive(Order::withTrashed()->findOrFail($trashed->id)->payer_snapshot['company']))->toBe(Arr::sortRecursive($blank))
        ->and(json_encode(app(OrderPayload::class)->build($order->load('items'), true), JSON_UNESCAPED_UNICODE))
        ->toContain('Удалённая компания')->not->toContain('500100732259')->not->toContain('Личная')->not->toContain('ИП Петрова');

    $this->actingAs(User::factory()->admin()->create());
    Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
        ->assertSee('Удалённая компания')->assertDontSee('ИП Петрова')->assertDontSee('500100732259')->assertDontSee('Личная');
    Livewire::test(ListOrders::class)->assertSee('Удалённая компания')->assertDontSee('ИП Петрова');

    expect(pdfText(app(OrderPdfRenderer::class)->document($order)))
        ->toContain('Удалённая компания')->not->toContain('ИП Петрова')->not->toContain('500100732259')->not->toContain('Личная')->not->toContain('ИНН ');
});

it('asks to confirm the closing also after companies were switched off (CO-10)', function (): void {
    Mail::fake();
    addMember($this->company, $this->second);
    companiesOn(['companies_enabled' => false]);
    signInCustomer($this, $this->owner->refresh());
    $this->post('/account/security/delete');
    $code = lastSentCode(VerificationPurpose::DeleteAccount);

    $this->get('/account/security/delete')->assertSee('data-closing-companies', false)->assertSee('ИП Петров');
    $this->post('/account/security/delete/confirm', ['code' => $code])->assertSessionHasErrors('close_companies');
    expect($this->owner->refresh()->deletion_requested_at)->toBeNull();
});

it('rolls the company back when its erasure fails midway, without a transaction of the caller (CO-10)', function (): void {
    addMember($this->company, $this->second);
    $order = companyOrder($this, $this->second, $this->company);
    CustomerCompany::updating(fn () => throw new RuntimeException('boom'));

    expect(fn () => app(CompanyAccountErasure::class)->erase($this->owner->id))->toThrow(RuntimeException::class);

    expect(memberOf($this->company, $this->owner))->not->toBeNull()
        ->and(memberOf($this->company, $this->second))->not->toBeNull()
        ->and($this->company->refresh()->name)->toBe('ИП Петров')
        ->and($order->refresh()->payer_snapshot['company']['inn'])->toBe('500100732259');
});

it('keeps the company when the account could not be deleted (CO-10, NF-179)', function (): void {
    addMember($this->company, $this->second);
    companyOrder($this, $this->second, $this->company);
    // Fails after the hook that hands the companies over, as a lost deadlock would.
    Customer::deleting(function (): void {
        throw new RuntimeException('no');
    });

    expect(fn () => $this->owner->delete())->toThrow(RuntimeException::class);
    expect($this->company->refresh()->customer_id)->toBe($this->owner->id)->and($this->company->archived_at)->toBeNull()
        ->and(memberOf($this->company, $this->owner))->not->toBeNull()->and(memberOf($this->company, $this->second))->not->toBeNull();
});

it('keeps the companies when the purge of unconfirmed accounts fails (CA-24, CO-10)', function (): void {
    $this->owner->forceFill(['email_verified_at' => null, 'created_at' => now()->subYear()])->save();
    addMember($this->company, $this->second);
    companyOrder($this, $this->second, $this->company);
    DB::listen(function ($query): void {
        if (str_starts_with($query->sql, 'delete from "customers"')) {
            throw new RuntimeException('no');
        }
    });

    expect(fn () => app(CustomerRetentionService::class)->purgeUnverified())->toThrow(RuntimeException::class);
    expect(Customer::query()->whereKey($this->owner->id)->exists())->toBeTrue()
        ->and($this->company->refresh()->customer_id)->toBe($this->owner->id)->and($this->company->archived_at)->toBeNull();
})->skip(fn () => DB::getDriverName() !== 'sqlite', 'the query is matched by the SQLite quoting');

it('anonymizes the payers of a closed company by a job and bumps the version of the orders (CO-10, OE-08)', function (): void {
    addMember($this->company, $this->second);
    $order = companyOrder($this, $this->second, $this->company);
    $version = (int) $order->refresh()->version;
    Queue::fake([AnonymizeCompanyPayers::class]);

    app(CustomerAnonymizer::class)->anonymize($this->owner);

    Queue::assertPushed(AnonymizeCompanyPayers::class, fn (AnonymizeCompanyPayers $job): bool => $job->companyId === $this->company->id);
    expect($order->refresh()->payer_snapshot['company']['inn'])->toBe('500100732259');

    (new AnonymizeCompanyPayers($this->company->id))->handle();

    expect($order->refresh()->payer_snapshot['company']['inn'])->toBe('')->and((int) $order->version)->toBe($version + 1);

    // A repeated run of the job changes nothing.
    (new AnonymizeCompanyPayers($this->company->id))->handle();
    expect((int) $order->refresh()->version)->toBe($version + 1);
});
