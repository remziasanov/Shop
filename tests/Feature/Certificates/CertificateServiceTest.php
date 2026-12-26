<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Enums\CertificateBasis;
use App\Enums\CertificateBatchStatus;
use App\Enums\CertificateOperation;
use App\Enums\GiftCertificateStatus;
use App\Exceptions\CertificateException;
use App\Models\AdminAuditEntry;
use App\Models\Customer;
use App\Models\GiftCertificate;
use App\Models\GiftCertificateBatch;
use App\Models\GiftCertificateTransaction;
use App\Models\User;
use App\Services\Certificates\CertificateAudit;
use App\Services\Certificates\CertificateBatchService;
use App\Services\Certificates\CertificateCode;
use App\Services\Certificates\CertificateExpiry;
use App\Services\Certificates\CertificateLedger;
use App\Services\Certificates\CertificateService;
use App\Services\Promo\PromoBatchGenerator;
use App\Services\Users\PermissionService;
use App\Settings\LoyaltySettings;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

/** GC-02…GC-08, GC-11, GC-26, GC-32: issue, the journal and the staff actions. */
beforeEach(function (): void {
    certificatesOn();
    $this->admin = User::factory()->admin()->create();
    $this->service = app(CertificateService::class);
});

function ledgerSum(GiftCertificate $certificate): int
{
    return (int) $certificate->transactions()->get()->sum(fn (GiftCertificateTransaction $row): int => Money::fromRubles($row->amount));
}

it('issues a certificate with a number, a code and the first journal row (GC-02…GC-05)', function (): void {
    $first = issueCertificate(['amount' => 300000, 'recipientName' => 'Анна', 'recipientEmail' => 'anna@example.test'], $this->admin);
    $second = issueCertificate([], $this->admin);
    $code = certificateCode($first);

    expect($first->number)->toBe('ПС-000001')->and($second->number)->toBe('ПС-000002')
        ->and($code)->toMatch('/^['.PromoBatchGenerator::ALPHABET.']{16}$/')
        ->and($first->code_tail)->toBe(substr($code, -4))
        ->and($first->code_hash)->toBe(app(CertificateCode::class)->hash($code))
        ->and($first->balance)->toBe('3000.00')->and($first->initial_amount)->toBe('3000.00')
        ->and($first->status)->toBe(GiftCertificateStatus::Active)
        ->and($first->expires_at->format('H:i:s'))->toBe('23:59:59')
        ->and($first->transactions()->pluck('kind')->all())->toBe([CertificateOperation::Issue])
        ->and(app(LoyaltySettings::class)->refresh()->certificates_used_at)->not->toBeNull();
});

it('normalizes what the buyer types and rejects what cannot be a code without a query (GC-03)', function (): void {
    $codes = app(CertificateCode::class);
    $code = 'K7MQ2PRX9WTD7KQ2';

    expect($codes->normalize(' k7mq-2prx 9wtd–7kq2 '))->toBe($code)
        ->and($codes->format($code))->toBe('K7MQ-2PRX-9WTD-7KQ2')
        ->and($codes->normalize('K7MQ2PRX9WTD7KQ'))->toBeNull()
        ->and($codes->normalize('K7MQ2PRX9WTD7KQ0'))->toBeNull()
        ->and($codes->normalize(null))->toBeNull();

    DB::enableQueryLog();
    expect(app(CertificateService::class)->find('NOT-A-CODE')->certificate)->toBeNull()
        ->and(DB::getQueryLog())->toBeEmpty();
});

it('keeps the code out of the database, the journal and the logs (GC-03, NF-153)', function (): void {
    $logged = [];
    Log::listen(function ($message) use (&$logged): void {
        $logged[] = $message->message.' '.json_encode($message->context);
    });

    $certificate = issueCertificate([], $this->admin);
    $code = certificateCode($certificate);
    $this->service->reveal($this->admin, $certificate, 'screen');
    $this->service->find($code);

    $formatted = app(CertificateCode::class)->format($code);
    $everything = json_encode([
        DB::table('gift_certificates')->get(), DB::table('gift_certificate_transactions')->get(), DB::table('admin_audit_log')->get(),
    ], JSON_UNESCAPED_UNICODE).implode(' ', $logged).$certificate->toJson().GiftCertificate::query()->listed()->first()->toJson();

    expect($everything)->not->toContain($code)->not->toContain($formatted)
        ->and($certificate->toArray())->not->toHaveKeys(['code_encrypted', 'code_hash'])
        ->and(GiftCertificate::LISTED)->not->toContain('code_encrypted', 'code_hash');
});

it('writes the audit without codes or recipients (GC-34)', function (): void {
    $certificate = issueCertificate(['recipientName' => 'Секретное Имя', 'recipientEmail' => 'secret@example.test'], $this->admin);
    $entry = AdminAuditEntry::query()->where('action', AuditAction::CertificateIssued->value)->firstOrFail();

    expect($entry->user_id)->toBe($this->admin->id)->and($entry->data['number'])->toBe($certificate->number)
        ->and(json_encode($entry->data, JSON_UNESCAPED_UNICODE))->not->toContain('Секретное')->not->toContain('secret@');
});

it('checks the amount, the expiry, the reason and the money of an offline sale (GC-05, GC-08)', function (array $data, string $key): void {
    certificatesOn(['certificate_max_amount' => 5000]);

    expect(fn () => issueCertificate($data, $this->admin))->toThrow(CertificateException::class)
        ->and(GiftCertificate::query()->count())->toBe(0);
})->with([
    'below 100' => [['amount' => 9900], 'amount_range'],
    'above the limit' => [['amount' => 600000], 'amount_range'],
    'kopecks' => [['amount' => 10050], 'amount_range'],
    'today' => [['expiresAt' => now()], 'expiry_past'],
    'no reason' => [['reason' => '  '], 'reason_required'],
    'offline without money' => [['basis' => CertificateBasis::PaidOffline], 'sale_required'],
    'bad e-mail' => [['recipientEmail' => 'nope'], 'recipient'],
]);

it('keeps the sale money only for an offline sale and allows no expiry (GC-05, GC-08)', function (): void {
    $paid = issueCertificate(['basis' => CertificateBasis::PaidOffline, 'saleAmount' => 100000, 'saleDocument' => 'Чек 7', 'expiresAt' => null], $this->admin);
    $gift = issueCertificate(['saleAmount' => 100000, 'saleDocument' => 'x'], $this->admin);

    expect($paid->sale_amount)->toBe('1000.00')->and($paid->expires_at)->toBeNull()->and($gift->sale_amount)->toBeNull();
});

it('refuses an issue while the switch is off and without the right (GC-01, NF-149)', function (): void {
    expect(fn () => issueCertificate([], User::factory()->manager()->create()))->toThrow(AuthorizationException::class);

    certificatesOn(['certificates_enabled' => false]);

    expect(fn () => issueCertificate([], $this->admin))->toThrow(CertificateException::class)
        ->and(GiftCertificate::query()->count())->toBe(0);
});

it('limits what one staff member issues a day, raising corrections included (GC-08, GC-26)', function (): void {
    certificatesOn(['certificate_daily_issue_limit' => 3000]);
    $certificate = issueCertificate(['amount' => 200000], $this->admin);
    $this->service->adjust($this->admin, $certificate, 50000, 'Доплата', $certificate->version);

    expect(fn () => issueCertificate(['amount' => 60000], $this->admin))->toThrow(CertificateException::class)
        ->and(fn () => $this->service->adjust($this->admin, $certificate->refresh(), 60000, 'Ещё', $certificate->version))->toThrow(CertificateException::class);

    // Another person, and the next day, are free again.
    issueCertificate(['amount' => 300000], User::factory()->admin()->create());
    $this->travel(1)->days();
    issueCertificate(['amount' => 300000], $this->admin);

    certificatesOn(['certificate_daily_issue_limit' => 0]);
    issueCertificate(['amount' => 5000000], $this->admin);

    expect(GiftCertificate::query()->count())->toBe(4);
});

it('blocks, unblocks, extends and voids with a version check (GC-26)', function (): void {
    $certificate = issueCertificate([], $this->admin);
    $stale = $certificate->version;

    $blocked = $this->service->block($this->admin, $certificate, 'Утерян', $stale);
    expect($blocked->status)->toBe(GiftCertificateStatus::Blocked)->and($blocked->blocked_reason)->toBe('Утерян')
        ->and(fn () => $this->service->unblock($this->admin, $blocked, $stale))->toThrow(CertificateException::class);

    $active = $this->service->unblock($this->admin, $blocked, $blocked->version);
    expect($active->status)->toBe(GiftCertificateStatus::Active)->and($active->blocked_reason)->toBeNull();

    $extended = $this->service->extend($this->admin, $active, now()->addYears(2), $active->version);
    expect($extended->expires_at->toDateString())->toBe(now()->addYears(2)->toDateString())
        ->and(fn () => $this->service->extend($this->admin, $extended, now()->addDays(5), $extended->version))->toThrow(CertificateException::class);

    $void = $this->service->void($this->admin, $extended, 'Ошибка', $extended->version);
    expect($void->status)->toBe(GiftCertificateStatus::Voided)->and($void->balance)->toBe('0.00')->and(ledgerSum($void))->toBe(0)
        ->and(fn () => $this->service->adjust($this->admin, $void, 100, 'x', $void->version))->toThrow(CertificateException::class)
        ->and(fn () => $this->service->void($this->admin, $void, 'x', $void->version))->toThrow(CertificateException::class)
        ->and(app(CertificateAudit::class)->all()['broken'])->toBe([]);

    expect(AdminAuditEntry::query()->pluck('action')->all())->toContain(
        AuditAction::CertificateBlocked->value, AuditAction::CertificateUnblocked->value, AuditAction::CertificateExtended->value, AuditAction::CertificateVoided->value,
    );
});

it('corrects the balance within zero and the largest nominal (GC-26)', function (): void {
    certificatesOn(['certificate_max_amount' => 2000]);
    $certificate = issueCertificate([], $this->admin);
    $adjust = fn (int $delta) => $this->service->adjust($this->admin, $certificate->refresh(), $delta, 'Причина', $certificate->version);

    $adjust(-100000);
    expect($certificate->refresh()->status)->toBe(GiftCertificateStatus::Used)->and($certificate->balance)->toBe('0.00');

    $adjust(150000);
    expect($certificate->refresh()->status)->toBe(GiftCertificateStatus::Active)->and($certificate->balance)->toBe('1500.00')
        ->and(fn () => $adjust(-200000))->toThrow(CertificateException::class)
        ->and(fn () => $adjust(60000))->toThrow(CertificateException::class)
        ->and(fn () => $adjust(0))->toThrow(CertificateException::class)
        ->and(ledgerSum($certificate))->toBe(150000)
        ->and($certificate->transactions()->orderByDesc('id')->value('comment'))->toBe('Причина');
});

it('checks each action against its own right on the server (NF-149)', function (): void {
    $certificate = issueCertificate([], $this->admin);
    $date = now()->addYears(2);
    $manager = User::factory()->manager()->create();
    $viewer = staffWith(['gift_certificates.view']);

    foreach ([$manager, $viewer] as $user) {
        foreach ([
            fn () => $this->service->block($user, $certificate, 'x', 0),
            fn () => $this->service->unblock($user, $certificate, 0),
            fn () => $this->service->extend($user, $certificate, $date, 0),
            fn () => $this->service->adjust($user, $certificate, -100, 'x', 0),
            fn () => $this->service->void($user, $certificate, 'x', 0),
            fn () => $this->service->updateDetails($user, $certificate, null, null, null, null, 0),
            fn () => $this->service->reveal($user, $certificate, 'screen'),
        ] as $action) {
            expect($action)->toThrow(AuthorizationException::class);
        }
    }

    $updater = staffWith(['gift_certificates.view', 'gift_certificates.update']);
    $this->service->block($updater, $certificate, 'x', 0);
    expect(fn () => $this->service->void($updater, $certificate, 'x', 1))->toThrow(AuthorizationException::class);
});

it('shows the code with the right, to the issuer once, and journals every showing (GC-32)', function (): void {
    $issuer = staffWith(['gift_certificates.view', 'gift_certificates.create']);
    $certificate = issueCertificate([], $issuer);

    expect($this->service->reveal($issuer, $certificate, 'issued', justIssued: true))->toBe(certificateCode($certificate))
        ->and(fn () => $this->service->reveal($issuer, $certificate, 'screen'))->toThrow(AuthorizationException::class)
        // Not the issuer: the flag alone gives nothing.
        ->and(fn () => $this->service->reveal(staffWith(['gift_certificates.create']), $certificate, 'issued', justIssued: true))->toThrow(AuthorizationException::class);

    $this->service->reveal(staffWith(['gift_certificates.reveal']), $certificate, 'screen');

    expect(AdminAuditEntry::query()->where('action', AuditAction::CertificateCodeRevealed->value)->count())->toBe(2);
});

it('binds a certificate to a customer and only that one may find it (GC-07, GC-11)', function (): void {
    $owner = Customer::factory()->create();
    $certificate = issueCertificate(['customerId' => $owner->id], $this->admin);
    $code = certificateCode($certificate);
    $unknown = $this->service->find('AAAA-AAAA-AAAA-AAAA');

    expect($this->service->find($code, $owner)->error)->toBeNull()
        ->and($this->service->find($code, Customer::factory()->create())->error)->toBe($unknown->error)
        ->and($this->service->find($code)->certificate)->toBeNull()
        ->and(fn () => issueCertificate(['customerId' => 999999], $this->admin))->toThrow(CertificateException::class);

    $this->service->updateDetails($this->admin, $certificate, 'Кто-то', null, null, null, $certificate->version);
    expect($this->service->find($code)->error)->toBeNull();
});

it('tells blocked and voided codes exactly like unknown ones, expired and used only to the right code (GC-11)', function (): void {
    $blocked = issueCertificate([], $this->admin);
    $void = issueCertificate([], $this->admin);
    $used = issueCertificate([], $this->admin);
    $expired = issueCertificate(['expiresAt' => now()->addDays(2)], $this->admin);
    $this->service->block($this->admin, $blocked, 'x', 0);
    $this->service->void($this->admin, $void, 'x', 0);
    app(CertificateLedger::class)->redeem($used->id, 100000);
    $this->travel(3)->days();
    $unknown = $this->service->find('AAAA-AAAA-AAAA-AAAA')->error;

    expect($this->service->find(certificateCode($blocked))->error)->toBe($unknown)
        ->and($this->service->find(certificateCode($void))->error)->toBe($unknown)
        ->and($this->service->find(certificateCode($used))->error)->toBe(__('certificates.messages.used'))
        ->and($this->service->find(certificateCode($expired))->error)->toContain($expired->expires_at->format('d.m.Y'));
});

it('keeps balance equal to the journal sum, appends only and never goes negative (GC-04, NF-152)', function (): void {
    $certificate = issueCertificate([], $this->admin);
    $ledger = app(CertificateLedger::class);
    $ledger->redeem($certificate->id, 30000);

    expect(fn () => $ledger->redeem($certificate->id, 80000))->toThrow(CertificateException::class)
        ->and(fn () => $ledger->post($certificate->id, CertificateOperation::Adjust, -200000))->toThrow(CertificateException::class)
        ->and(fn () => $certificate->transactions()->first()->update(['amount' => '1.00']))->toThrow(LogicException::class)
        ->and(fn () => $certificate->transactions()->first()->delete())->toThrow(LogicException::class)
        ->and(fn () => $certificate->delete())->toThrow(LogicException::class);

    $ledger->redeem($certificate->id, 70000);
    $certificate->refresh();

    expect($certificate->status)->toBe(GiftCertificateStatus::Used)->and($certificate->last_used_at)->not->toBeNull()
        ->and(ledgerSum($certificate))->toBe(0)
        ->and($certificate->transactions()->orderBy('id')->pluck('balance_after')->all())->toBe(['1000.00', '700.00', '0.00'])
        ->and(app(CertificateAudit::class)->broken([$certificate->id]))->toBe([]);

    DB::table('gift_certificates')->where('id', $certificate->id)->update(['balance' => '5.00']);
    expect(app(CertificateAudit::class)->broken([$certificate->id]))->toBe([$certificate->number]);
});

it('issues a batch in chunks through the queue job (GC-06)', function (): void {
    $batch = app(CertificateBatchService::class)->create($this->admin, 'Праздник', 150, 10000, now()->addMonth(), CertificateBasis::Gift, 'Акция');

    $batch->refresh();
    expect($batch->status)->toBe(CertificateBatchStatus::Done)->and($batch->issued)->toBe(150)
        ->and(GiftCertificate::query()->where('batch_id', $batch->id)->count())->toBe(150)
        ->and(GiftCertificate::query()->distinct()->count('code_hash'))->toBe(150)
        ->and(GiftCertificate::query()->orderByDesc('id')->value('number'))->toBe('ПС-000150')
        ->and(app(CertificateAudit::class)->all())->toBe(['checked' => 150, 'broken' => []])
        ->and(AdminAuditEntry::query()->where('action', AuditAction::CertificateBatchIssued->value)->count())->toBe(1);
});

it('stops at the deadline and continues, and a failed or stuck batch can be resumed (GC-06, NF-150)', function (): void {
    Queue::fake();
    $service = app(CertificateBatchService::class);
    $batch = $service->create($this->admin, 'Две пачки', 150, 10000, null, CertificateBasis::Gift, 'Акция');

    expect($service->run($batch->id, microtime(true) - 1))->toBeFalse()
        ->and($batch->refresh()->issued)->toBe(CertificateBatchService::CHUNK)->and($batch->status)->toBe(CertificateBatchStatus::Running)
        ->and($service->canResume($batch))->toBeFalse()
        ->and($service->resume($this->admin, $batch))->toBeFalse();

    $this->travel(11)->minutes();
    expect($service->resume($this->admin, $batch))->toBeTrue()
        ->and($service->run($batch->id))->toBeTrue()
        ->and($batch->refresh()->issued)->toBe(150)->and($batch->status)->toBe(CertificateBatchStatus::Done);
});

it('checks the whole batch against the daily limit and reserves it (GC-06, GC-08)', function (): void {
    Queue::fake();
    certificatesOn(['certificate_daily_issue_limit' => 1000]);
    $service = app(CertificateBatchService::class);
    $batch = fn (int $count) => $service->create($this->admin, 'П', $count, 10000, null, CertificateBasis::Gift, 'Акция');

    expect(fn () => $batch(11))->toThrow(CertificateException::class);
    $batch(8);

    // The rest of the running batch is reserved, its certificates are not counted twice.
    expect(fn () => issueCertificate(['amount' => 30000], $this->admin))->toThrow(CertificateException::class);
    $service->run(GiftCertificateBatch::query()->value('id'));
    issueCertificate(['amount' => 20000], $this->admin);
    expect(fn () => issueCertificate(['amount' => 10000], $this->admin))->toThrow(CertificateException::class);
});

it('refuses a batch outside 2…500, paid offline, without the right or with the switch off (GC-06)', function (): void {
    $service = app(CertificateBatchService::class);
    $create = fn (User $user, int $count, CertificateBasis $basis = CertificateBasis::Gift) => $service->create($user, 'П', $count, 10000, null, $basis, 'Акция');

    expect(fn () => $create($this->admin, 1))->toThrow(CertificateException::class)
        ->and(fn () => $create($this->admin, 501))->toThrow(CertificateException::class)
        ->and(fn () => $create($this->admin, 5, CertificateBasis::PaidOffline))->toThrow(CertificateException::class)
        ->and(fn () => $create(User::factory()->manager()->create(), 5))->toThrow(AuthorizationException::class);

    certificatesOn(['certificates_enabled' => false]);
    expect(fn () => $create($this->admin, 5))->toThrow(CertificateException::class)->and(GiftCertificateBatch::query()->count())->toBe(0);
});

it('hashes a code with a sub-key of the application key (GC-03, D-342)', function (): void {
    $code = 'K7MQ2PRX9WTD7KQ2';
    $key = app('encrypter')->getKey();

    expect(app(CertificateCode::class)->hash($code))
        ->toBe(hash_hmac('sha256', $code, hash_hmac('sha256', 'gift-certificate-code', $key, true)))
        ->not->toBe(hash_hmac('sha256', $code, $key));
});

it('burns at once what comes back to an expired certificate when the restore term is 0 (GC-24, D2)', function (CertificateOperation $kind): void {
    certificatesOn(['certificate_restore_days' => 0]);
    $ledger = app(CertificateLedger::class);
    $certificate = issueCertificate(['expiresAt' => now()->addDays(2)], $this->admin);
    $spent = issueCertificate(['expiresAt' => now()->addDays(2)], $this->admin);
    $ledger->redeem($certificate->id, 30000);
    $ledger->redeem($spent->id, 100000);
    $this->travel(3)->days();
    app(CertificateExpiry::class)->run();

    foreach ([$certificate, $spent] as $expired) {
        $result = $ledger->post($expired->id, $kind, 20000);

        expect($result->balance)->toBe('0.00')->and($result->status)->toBe(GiftCertificateStatus::Expired)
            ->and($expired->transactions()->orderByDesc('id')->limit(2)->pluck('amount')->all())->toBe(['-200.00', '200.00'])
            ->and($expired->transactions()->orderByDesc('id')->first()->kind)->toBe(CertificateOperation::Expire);
    }

    expect(app(CertificateAudit::class)->all()['broken'])->toBe([]);

    // Extending later gives back everything that burnt since the last extension (D3).
    $certificate->refresh();
    $extended = $this->service->extend($this->admin, $certificate, now()->addDays(30), $certificate->version);
    expect($extended->balance)->toBe('900.00')->and($extended->status)->toBe(GiftCertificateStatus::Active);
})->with([CertificateOperation::Restore, CertificateOperation::Refund]);

it('moves a near or passed term when money comes back and the restore term is set (GC-24)', function (): void {
    certificatesOn(['certificate_restore_days' => 30]);
    $ledger = app(CertificateLedger::class);
    $expired = issueCertificate(['expiresAt' => now()->addDays(2)], $this->admin);
    $long = issueCertificate(['expiresAt' => now()->addYear()], $this->admin);
    $blocked = issueCertificate(['expiresAt' => now()->addDays(5)], $this->admin);
    $ledger->redeem($long->id, 30000);
    $ledger->redeem($blocked->id, 30000);
    $this->service->block($this->admin, $blocked->refresh(), 'x', $blocked->version);
    $this->travel(3)->days();
    app(CertificateExpiry::class)->run();

    $restored = $ledger->post($expired->id, CertificateOperation::Refund, 20000);
    expect($restored->status)->toBe(GiftCertificateStatus::Active)->and($restored->balance)->toBe('200.00')
        ->and($restored->expires_at->toDateString())->toBe(now()->addDays(30)->toDateString())
        ->and($expired->transactions()->orderByDesc('id')->first()->only(['kind', 'amount']))->toBe(['kind' => CertificateOperation::Extend, 'amount' => '0.00']);

    $untouched = $ledger->post($long->id, CertificateOperation::Restore, 30000);
    expect($untouched->expires_at->toDateString())->toBe($long->expires_at->toDateString())
        ->and($long->transactions()->where('kind', CertificateOperation::Extend->value)->count())->toBe(0);

    $held = $ledger->post($blocked->id, CertificateOperation::Restore, 30000);
    expect($held->status)->toBe(GiftCertificateStatus::Blocked)->and($held->balance)->toBe('1000.00')
        ->and($held->expires_at->toDateString())->toBe(now()->addDays(30)->toDateString())
        ->and(app(CertificateAudit::class)->all()['broken'])->toBe([]);
});

it('stops a batch whose author has lost the right (NF-149)', function (): void {
    Queue::fake();
    $service = app(CertificateBatchService::class);
    $author = staffWith(['gift_certificates.view', 'gift_certificates.create']);
    $batch = $service->create($author, 'П', 150, 10000, null, CertificateBasis::Gift, 'Акция');
    $service->run($batch->id, microtime(true) - 1);
    $author->forceFill(['is_active' => false])->save();
    app(PermissionService::class)->flush();

    expect($service->run($batch->id))->toBeTrue()
        ->and($batch->refresh()->status)->toBe(CertificateBatchStatus::Failed)->and($batch->issued)->toBe(CertificateBatchService::CHUNK);
});
