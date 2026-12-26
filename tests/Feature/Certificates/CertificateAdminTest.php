<?php

declare(strict_types=1);

use App\Enums\CertificateBasis;
use App\Enums\GiftCertificateStatus;
use App\Filament\Pages\Settings\ManageLoyaltySettings;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\Customers\RelationManagers\GiftCertificatesRelationManager;
use App\Filament\Resources\GiftCertificateBatches\Pages\ListGiftCertificateBatches;
use App\Filament\Resources\GiftCertificates\GiftCertificateResource;
use App\Filament\Resources\GiftCertificates\Pages\ListGiftCertificates;
use App\Filament\Resources\GiftCertificates\Pages\ViewGiftCertificate;
use App\Filament\Resources\GiftCertificates\RelationManagers\TransactionsRelationManager;
use App\Models\AdminAuditEntry;
use App\Models\Customer;
use App\Models\GiftCertificate;
use App\Models\User;
use App\Services\Certificates\CertificateCode;
use App\Settings\LoyaltySettings;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/** GC-05, GC-28, GC-29, GC-32, NF-148, NF-149: the admin section, the settings page and the pages with codes. */
beforeEach(function (): void {
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
});

function adminUrl(string $path): string
{
    return '/'.trim((string) config('shop.admin_path'), '/').'/'.$path;
}

it('keeps every switch off after the migrations and the certificate switch locked (NF-148)', function (): void {
    $settings = app(LoyaltySettings::class);

    expect([$settings->certificates_enabled, $settings->points_enabled, $settings->referral_enabled])->toBe([false, false, false])
        ->and($settings->certificate_max_amount)->toBe(50000)->and($settings->certificate_daily_issue_limit)->toBe(100000);

    Livewire::test(ManageLoyaltySettings::class)
        ->assertFormFieldDisabled('certificates_enabled')
        ->assertSee(__('certificates.settings.locked'))
        ->assertSee(__('loyalty.settings.points_locked'))
        ->fillForm(['certificate_max_amount' => 7000])
        // A forged value of the disabled toggle must not switch the feature on.
        ->set('data.certificates_enabled', true)
        ->call('save')->assertHasNoFormErrors();

    expect(app(LoyaltySettings::class)->refresh()->certificate_max_amount)->toBe(7000)
        ->and(app(LoyaltySettings::class)->certificates_enabled)->toBeFalse()
        ->and(AdminAuditEntry::query()->where('action', 'loyalty.settings_changed')->count())->toBe(1);
});

it('opens the settings page only with the rights (NF-149)', function (): void {
    expect(ManageLoyaltySettings::canAccess())->toBeTrue();

    $this->actingAs(User::factory()->manager()->create());
    expect(ManageLoyaltySettings::canAccess())->toBeFalse();
});

it('has no section while the switch is off and nothing was issued, and keeps it for existing ones (GC-01, GC-28)', function (): void {
    expect(GiftCertificateResource::canViewAny())->toBeFalse();
    $this->get(adminUrl('certificates'))->assertForbidden();

    certificatesOn();
    issueCertificate([], $this->admin);
    certificatesOn(['certificates_enabled' => false]);

    expect(GiftCertificateResource::canViewAny())->toBeTrue();
    Livewire::test(ListGiftCertificates::class)->assertActionHidden('issue')->assertActionHidden('issueBatch');
});

it('lists certificates with the liabilities and no code (GC-28)', function (): void {
    certificatesOn();
    $certificate = issueCertificate(['amount' => 300000, 'recipientName' => 'Анна'], $this->admin);
    $code = certificateCode($certificate);

    $component = Livewire::test(ListGiftCertificates::class)
        ->assertCanSeeTableRecords([$certificate])
        ->assertSee('••••'.$certificate->code_tail)
        ->assertSee('Обязательства (действующие и заблокированные): 1 на сумму')
        ->searchTable($certificate->code_tail)->assertCanSeeTableRecords([$certificate])
        ->searchTable('Анна')->assertCanSeeTableRecords([$certificate])
        ->filterTable('status', GiftCertificateStatus::Voided->value)->assertCanNotSeeTableRecords([$certificate]);

    expect($component->html())->not->toContain($code)->not->toContain($certificate->code_hash)
        ->and(GiftCertificateResource::getEloquentQuery()->toSql())->not->toContain('code_encrypted');
});

it('issues from the list and shows the code once on a plain page, never in a component (GC-05, GC-03)', function (): void {
    certificatesOn();

    Livewire::test(ListGiftCertificates::class)->callAction('issue', [
        'amount' => 3000, 'expiry_mode' => 'days', 'days' => 365, 'basis' => CertificateBasis::Gift->value, 'reason' => 'Розыгрыш',
    ])->assertHasNoActionErrors();

    $certificate = GiftCertificate::query()->firstOrFail();
    $code = app(CertificateCode::class)->format(certificateCode($certificate));
    $url = route('admin.certificates.code', ['certificate' => $certificate->id]);

    $page = $this->get($url)->assertOk()->assertSee($code);
    expect($page->headers->get('Cache-Control'))->toContain('no-store');

    // The one-time grant is spent.
    $this->get($url)->assertRedirect(GiftCertificateResource::getUrl('view', ['record' => $certificate]));
    expect(json_encode(session()->all()))->not->toContain(certificateCode($certificate))
        ->and(AdminAuditEntry::query()->where('action', 'certificate.code_revealed')->count())->toBe(1);
});

it('hides the code and the actions from a Manager and refuses the direct requests (GC-32, NF-149)', function (): void {
    certificatesOn();
    $certificate = issueCertificate([], $this->admin);
    $this->actingAs(User::factory()->manager()->create());

    Livewire::test(ListGiftCertificates::class)->assertOk()->assertActionHidden('issue')->assertActionHidden('export');
    Livewire::test(ViewGiftCertificate::class, ['record' => $certificate->id])
        ->assertActionHidden('showCode')->assertActionHidden('downloadPdf')->assertActionHidden('block')
        ->assertActionHidden('adjust')->assertActionHidden('void')->assertActionHidden('extend')->assertActionHidden('editDetails');

    $this->get(route('admin.certificates.pdf', ['certificate' => $certificate->id]))->assertForbidden();
    $this->get(route('admin.certificates.code', ['certificate' => $certificate->id]))->assertRedirect();
    expect(AdminAuditEntry::query()->where('action', 'certificate.code_revealed')->count())->toBe(0);

    // Without the view right nothing opens at all.
    $this->actingAs(staffWith(['gift_certificates.reveal']));
    $this->get(route('admin.certificates.pdf', ['certificate' => $certificate->id]))->assertForbidden();
});

it('runs the staff actions of the card (GC-26, GC-29)', function (): void {
    certificatesOn();
    $certificate = issueCertificate([], $this->admin);
    $view = fn () => Livewire::test(ViewGiftCertificate::class, ['record' => $certificate->id]);

    $view()->assertSee($certificate->number)->callAction('block', ['reason' => 'Утерян'])->assertHasNoActionErrors();
    expect($certificate->refresh()->status)->toBe(GiftCertificateStatus::Blocked);
    $view()->callAction('unblock');
    $view()->callAction('adjust', ['amount' => '-250,50', 'reason' => 'Ошибка'])->assertHasNoActionErrors();
    expect($certificate->refresh()->balance)->toBe('749.50');
    $view()->callAction('extend', ['date' => now()->addYears(2)->toDateString()])->assertHasNoActionErrors();
    $view()->callAction('void', ['reason' => 'Ошибка']);
    expect($certificate->refresh()->status)->toBe(GiftCertificateStatus::Voided);

    Livewire::test(TransactionsRelationManager::class, ['ownerRecord' => $certificate, 'pageClass' => ViewGiftCertificate::class])
        ->assertCanSeeTableRecords($certificate->transactions()->get());
});

it('lets «redeem» or «reveal» find a certificate by its full code, 20 times an hour (GC-28, GC-11)', function (): void {
    certificatesOn();
    $certificate = issueCertificate([], $this->admin);
    $code = certificateCode($certificate);
    $this->actingAs(User::factory()->manager()->create());

    $this->get(route('admin.certificates.find-form'))->assertOk();
    $this->post(route('admin.certificates.find'), ['certificate_code' => strtolower($code)])
        ->assertRedirect(GiftCertificateResource::getUrl('view', ['record' => $certificate]));

    foreach (range(1, 19) as $i) {
        $this->post(route('admin.certificates.find'), ['certificate_code' => 'AAAA-AAAA-AAAA-AAAA'])->assertStatus(422);
    }

    $this->post(route('admin.certificates.find'), ['certificate_code' => $code])->assertStatus(422)->assertSee('Слишком много попыток');
    expect(json_encode(session()->all()))->not->toContain($code);

    $this->actingAs(staffWith(['gift_certificates.view']));
    $this->get(route('admin.certificates.find-form'))->assertForbidden();
});

it('shows named certificates on the customer card only with the right (GC-29)', function (): void {
    certificatesOn();
    $customer = Customer::factory()->create();
    $certificate = issueCertificate(['customerId' => $customer->id], $this->admin);
    $page = ViewCustomer::class;

    expect(GiftCertificatesRelationManager::canViewForRecord($customer, $page))->toBeTrue();
    Livewire::test(GiftCertificatesRelationManager::class, ['ownerRecord' => $customer, 'pageClass' => $page])->assertCanSeeTableRecords([$certificate]);

    $this->actingAs(staffWith(['customers.view']));
    expect(GiftCertificatesRelationManager::canViewForRecord($customer, $page))->toBeFalse();
});

it('lists batches without a query per row (GC-06)', function (): void {
    certificatesOn();
    Livewire::test(ListGiftCertificates::class)->callAction('issueBatch', [
        'name' => 'Праздник', 'count' => 3, 'amount' => 1000, 'expiry_mode' => 'none', 'basis' => CertificateBasis::Gift->value, 'reason' => 'Акция',
    ])->assertHasNoActionErrors();

    Livewire::test(ListGiftCertificateBatches::class)->assertSee('Праздник')->assertSee('3 / 3');

    DB::enableQueryLog();
    Livewire::test(ListGiftCertificates::class)->assertOk();
    $three = count(DB::getQueryLog());
    DB::flushQueryLog();

    foreach (range(1, 5) as $i) {
        issueCertificate(['customerId' => Customer::factory()->create()->id], $this->admin);
    }

    DB::flushQueryLog();
    Livewire::test(ListGiftCertificates::class)->assertOk();
    // One more for the eager load of the customers that now exist; nothing per row.
    expect(count(DB::getQueryLog()))->toBeLessThanOrEqual($three + 1);
});
