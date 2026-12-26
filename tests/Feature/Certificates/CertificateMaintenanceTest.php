<?php

declare(strict_types=1);

use App\Enums\CertificateOperation;
use App\Enums\GiftCertificateStatus;
use App\Filament\Resources\GiftCertificates\Pages\ListGiftCertificates;
use App\Models\Cart;
use App\Models\Customer;
use App\Models\GiftCertificate;
use App\Models\User;
use App\Services\Certificates\CertificateExpiry;
use App\Services\Certificates\CertificateLedger;
use App\Services\Certificates\CertificatePersonalData;
use App\Services\Certificates\CertificateService;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\System\EnvironmentChecker;
use App\Support\Money;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/** GC-24…GC-26, NF-150, NF-154, NF-157: expiry, the command, personal data and the doctor. */
beforeEach(function (): void {
    certificatesOn();
    $this->admin = User::factory()->admin()->create();
});

it('expires certificates past their term and writes off the balance once (GC-25)', function (): void {
    $active = issueCertificate(['expiresAt' => now()->addDays(2)], $this->admin);
    $used = issueCertificate(['expiresAt' => now()->addDays(2)], $this->admin);
    $blocked = issueCertificate(['expiresAt' => now()->addDays(2)], $this->admin);
    $forever = issueCertificate(['expiresAt' => null], $this->admin);
    app(CertificateLedger::class)->redeem($used->id, 100000);
    app(CertificateService::class)->block($this->admin, $blocked, 'x', 0);
    $this->travel(3)->days();

    $this->artisan('shop:loyalty')->expectsOutputToContain('2')->assertSuccessful();
    $this->artisan('shop:loyalty')->assertSuccessful();

    expect($active->refresh()->status)->toBe(GiftCertificateStatus::Expired)->and($active->balance)->toBe('0.00')
        ->and($active->transactions()->pluck('kind')->all())->toBe([CertificateOperation::Issue, CertificateOperation::Expire])
        ->and($used->refresh()->status)->toBe(GiftCertificateStatus::Expired)
        ->and($used->transactions()->where('kind', CertificateOperation::Expire->value)->count())->toBe(0)
        ->and($blocked->refresh()->status)->toBe(GiftCertificateStatus::Blocked)->and($blocked->balance)->toBe('1000.00')
        ->and($forever->refresh()->status)->toBe(GiftCertificateStatus::Active);

    // Unblocking past the term expires it at once; extending an expired one gives the burnt money back.
    $unblocked = app(CertificateService::class)->unblock($this->admin, $blocked, $blocked->version);
    expect($unblocked->status)->toBe(GiftCertificateStatus::Expired)->and($unblocked->balance)->toBe('0.00');

    $extended = app(CertificateService::class)->extend($this->admin, $active, now()->addDays(90), $active->version);
    expect($extended->status)->toBe(GiftCertificateStatus::Active)->and($extended->balance)->toBe('1000.00');

    // A used one that expired has nothing to give back.
    $usedExtended = app(CertificateService::class)->extend($this->admin, $used->refresh(), now()->addDays(90), $used->version);
    expect($usedExtended->status)->toBe(GiftCertificateStatus::Used)->and($usedExtended->balance)->toBe('0.00');
    $this->artisan('shop:loyalty', ['--audit' => true])->assertSuccessful();
});

it('resumes from the saved place within its time budget (NF-150)', function (): void {
    foreach (range(1, 3) as $i) {
        issueCertificate(['expiresAt' => now()->addDays(2)], $this->admin);
    }

    $this->travel(3)->days();
    $expiry = app(CertificateExpiry::class);

    expect($expiry->run(microtime(true) - 1))->toBe(['enabled' => true, 'expired' => 1])
        ->and(Cache::get(CertificateExpiry::CURSOR_KEY))->toBeGreaterThan(0)
        ->and($expiry->run())->toBe(['enabled' => true, 'expired' => 2])
        ->and(Cache::get(CertificateExpiry::CURSOR_KEY))->toBe(0);
});

it('makes no data query while off or unused (NF-148)', function (): void {
    certificatesOn(['certificates_enabled' => false]);
    app(CertificateExpiry::class)->run();
    DB::enableQueryLog();
    $this->artisan('shop:loyalty')->assertSuccessful();

    expect(collect(DB::getQueryLog())->pluck('query')->reject(fn (string $sql): bool => str_contains($sql, 'settings'))->all())->toBe([]);
});

it('reports broken balances from the audit, read only (NF-152)', function (): void {
    $certificate = issueCertificate([], $this->admin);
    DB::table('gift_certificates')->where('id', $certificate->id)->update(['balance' => '1.00']);

    $this->artisan('shop:loyalty', ['--audit' => true])->expectsOutputToContain($certificate->number)->assertFailed();
    expect($certificate->refresh()->balance)->toBe('1.00');
});

it('checks certificates in shop:doctor only once one exists (NF-157, GC-03)', function (): void {
    $check = fn () => collect(app(EnvironmentChecker::class)->run())->firstWhere('key', 'certificates');

    expect($check())->toBeNull();

    $certificate = issueCertificate([], $this->admin);
    expect($check()->status->value)->toBe('ok');

    DB::table('gift_certificates')->where('id', $certificate->id)->update(['code_encrypted' => 'broken']);
    expect($check()->value)->toBe(__('system.values.certificates_key'));

    DB::table('gift_certificates')->where('id', $certificate->id)->update(['balance' => '2.00']);
    expect($check()->value)->toContain($certificate->number);
});

it('unbinds named certificates on anonymization and keeps the money (NF-154)', function (): void {
    $customer = Customer::factory()->create();
    $certificate = issueCertificate(['customerId' => $customer->id, 'recipientName' => 'Анна', 'recipientEmail' => 'a@example.test', 'message' => 'Привет'], $this->admin);
    app(CertificateService::class)->adjust($this->admin, $certificate, -1000, 'Анна просила', 0);

    app(CustomerAnonymizer::class)->anonymize($customer);
    $certificate->refresh();

    expect([$certificate->customer_id, $certificate->recipient_name, $certificate->recipient_email, $certificate->message])->toBe([null, null, null, null])
        ->and($certificate->balance)->toBe('990.00')->and($certificate->status)->toBe(GiftCertificateStatus::Active)
        ->and($certificate->transactions()->whereNotNull('comment')->count())->toBe(0);
});

it('forgets recipients without an account 180 days after the certificate is finished (NF-154)', function (): void {
    $finished = issueCertificate(['recipientName' => 'Анна'], $this->admin);
    $live = issueCertificate(['recipientName' => 'Борис', 'expiresAt' => null], $this->admin);
    app(CertificateService::class)->void($this->admin, $finished, 'x', 0);
    $purge = fn () => app(CertificatePersonalData::class)->purgeRecipients(microtime(true) + 5);

    $this->travel(179)->days();
    expect($purge())->toBe(0);
    $this->travel(2)->days();
    expect($purge())->toBe(1)
        ->and($finished->refresh()->recipient_name)->toBeNull()->and($live->refresh()->recipient_name)->toBe('Борис')
        ->and(GiftCertificate::query()->count())->toBe(2);
});

it('reports a changed application key even while the old one still decrypts (GC-03)', function (): void {
    issueCertificate([], $this->admin);
    $check = fn () => collect(app(EnvironmentChecker::class)->run())->firstWhere('key', 'certificates');
    $old = app('encrypter')->getKey();

    // APP_KEY replaced, the old one kept in APP_PREVIOUS_KEYS.
    $new = str_repeat('n', 32);
    $encrypter = (new Encrypter($new, config('app.cipher')))->previousKeys([$old]);
    $this->app->instance('encrypter', $encrypter);
    $this->app->instance(Illuminate\Contracts\Encryption\Encrypter::class, $encrypter);
    Crypt::clearResolvedInstances();

    expect($check()->value)->toBe(__('system.values.certificates_key'));
});

it('counts active and blocked certificates as liabilities (GC-28)', function (): void {
    $blocked = issueCertificate([], $this->admin);
    issueCertificate(['amount' => 200000, 'expiresAt' => now()->addDays(10)], $this->admin);
    $void = issueCertificate([], $this->admin);
    issueCertificate(['expiresAt' => now()->addDays(2)], $this->admin);
    app(CertificateService::class)->block($this->admin, $blocked, 'x', 0);
    app(CertificateService::class)->void($this->admin, $void, 'x', 0);
    $this->travel(3)->days();
    $this->actingAs($this->admin);

    Livewire::test(ListGiftCertificates::class)->assertSee(__('certificates.summary', [
        'count' => 2, 'money' => Money::format(300000), 'soon' => 1, 'soon_money' => Money::format(200000),
    ]));

    expect(collect(app(EnvironmentChecker::class)->run())->firstWhere('key', 'certificates')->value)
        ->toBe(__('system.values.certificates_ok', ['money' => Money::format(300000)]));
});

it('forgets the recipient of certificates sent to the address of an anonymized customer (NF-154)', function (): void {
    $customer = Customer::factory()->create(['email' => 'anna@example.test']);
    $gift = issueCertificate(['recipientName' => 'Анна', 'recipientEmail' => 'Anna@Example.test', 'message' => 'Анне'], $this->admin);
    $other = issueCertificate(['recipientName' => 'Борис', 'recipientEmail' => 'boris@example.test'], $this->admin);

    app(CustomerAnonymizer::class)->anonymize($customer);

    expect([$gift->refresh()->recipient_name, $gift->recipient_email, $gift->message])->toBe([null, null, null])
        ->and($gift->balance)->toBe('1000.00')->and($other->refresh()->recipient_name)->toBe('Борис');
});

it('touches certificates after the carts on anonymization (NF-152)', function (): void {
    $customer = Customer::factory()->create();
    Cart::factory()->create(['customer_id' => $customer->id]);
    issueCertificate(['customerId' => $customer->id], $this->admin);
    DB::enableQueryLog();

    app(CustomerAnonymizer::class)->anonymize($customer);

    $queries = collect(DB::getQueryLog())->pluck('query');
    expect($queries->search(fn (string $sql): bool => str_starts_with($sql, 'delete from') && str_contains($sql, 'carts')))
        ->toBeLessThan($queries->search(fn (string $sql): bool => str_contains($sql, 'gift_certificates')));
});
