<?php

declare(strict_types=1);

use App\Models\Customer;
use App\Models\User;
use App\Services\Certificates\CertificateLedger;
use App\Services\Certificates\CertificateService;
use App\Services\Promo\AttemptScope;
use App\Services\Promo\PromoAttemptGuard;

/** GC-17, GC-11: the balance page and the brute-force limits. */
beforeEach(function (): void {
    certificatesOn();
    $this->admin = User::factory()->admin()->create();
});

it('answers 404 while certificates or the page are off (GC-01, GC-17)', function (): void {
    certificatesOn(['certificates_enabled' => false]);
    $this->get('/gift-card')->assertNotFound();
    $this->post('/gift-card', ['certificate_code' => 'AAAA'])->assertNotFound();

    certificatesOn(['certificate_balance_page' => false]);
    $this->get('/gift-card')->assertNotFound();
});

it('shows balance, expiry, status and operations without the code or any order (GC-17)', function (): void {
    $certificate = issueCertificate(['amount' => 300000, 'recipientName' => 'Анна'], $this->admin);
    app(CertificateLedger::class)->redeem($certificate->id, 260000);
    $code = certificateCode($certificate);

    $this->get('/gift-card')->assertOk()->assertSee('name="certificate_code"', false)->assertSee('noindex', false);
    $response = $this->post('/gift-card', ['certificate_code' => strtolower($code)])->assertOk()
        ->assertSee('••••'.$certificate->code_tail)->assertSee($certificate->expires_at->format('d.m.Y'))
        ->assertSee(__('certificates.operation.redeem'))->assertDontSee('Анна');

    expect($response->getContent())->toContain('400')->not->toContain($code)->not->toContain(strtolower($code))->not->toContain($certificate->number)
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and(json_encode(session()->all()))->not->toContain($code);
});

it('shows a named certificate to its signed-in owner only (GC-07, GC-17)', function (): void {
    $owner = Customer::factory()->create();
    $certificate = issueCertificate(['customerId' => $owner->id], $this->admin);
    $code = certificateCode($certificate);

    $this->post('/gift-card', ['certificate_code' => $code])->assertSee(__('certificates.messages.not_found'))->assertDontSee($certificate->code_tail);
    signInCustomer($this, $owner);
    $this->post('/gift-card', ['certificate_code' => $code])->assertSee($certificate->code_tail);
});

it('pauses after three failures, without touching the promo counters (GC-11, D-343)', function (): void {
    $certificate = issueCertificate([], $this->admin);
    $service = app(CertificateService::class);
    $try = fn (string $code) => $service->findGuarded($code, null, '203.0.113.5', 'session-1');

    foreach (range(1, 3) as $i) {
        expect($try('AAAA-AAAA-AAAA-AAAA')->error)->toBe(__('certificates.messages.not_found'));
    }

    $blocked = $try(certificateCode($certificate));
    expect($blocked->wait)->toBeGreaterThan(0)->and($blocked->certificate)->toBeNull()->and($blocked->error)->toContain('Слишком много');

    // The promo code input of the same visitor is not affected.
    expect(app(PromoAttemptGuard::class)->attempt('203.0.113.5', 'session-1'))->toBe(0);

    $this->travel(61)->seconds();
    expect($try(certificateCode($certificate))->error)->toBeNull();
});

it('allows 5 attempts a minute and 20 an hour per address and session (GC-11)', function (): void {
    $guard = app(PromoAttemptGuard::class);
    $scope = AttemptScope::certificate();

    foreach (range(1, 5) as $i) {
        expect($guard->attempt('203.0.113.9', 's', $scope))->toBe(0);
    }

    expect($guard->attempt('203.0.113.9', 'another-session', $scope))->toBeGreaterThan(0);

    foreach (range(1, 3) as $minute) {
        $this->travel(61)->seconds();

        foreach (range(1, 5) as $i) {
            $guard->attempt('203.0.113.9', 's', $scope);
        }
    }

    $this->travel(61)->seconds();
    expect($guard->attempt('203.0.113.9', 's', $scope))->toBeGreaterThan(60)
        // IPv6 hosts of one /64 share the counter.
        ->and(array_sum(array_map(fn (int $i): int => $guard->attempt('2001:db8:1:2::'.$i, 'v6-'.$i, $scope) > 0 ? 1 : 0, range(1, 6))))->toBe(1);
});

it('counts failures over the whole site and warns from 200 an hour (GC-11)', function (): void {
    $guard = app(PromoAttemptGuard::class);
    $scope = AttemptScope::certificate();

    foreach (range(1, 200) as $i) {
        $guard->failed('198.51.100.'.($i % 250), 's'.$i, $scope);
    }

    expect($guard->siteFailures())->toBe(AttemptScope::SITE_WARNING);
});

it('does not echo a failed code back or keep it for the next request (GC-03)', function (): void {
    $response = $this->post('/gift-card', ['certificate_code' => 'ZZZZ-ZZZZ-ZZZZ-ZZZZ'])->assertOk();

    expect($response->getContent())->not->toContain('ZZZZ-ZZZZ')->and(session()->all())->not->toHaveKey('_old_input');
});
