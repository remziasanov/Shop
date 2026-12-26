<?php

declare(strict_types=1);

use App\Models\GiftCertificate;
use App\Models\User;
use App\Services\Certificates\CertificateAudit;
use App\Services\Certificates\CertificateLedger;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/**
 * NF-152: two PHP processes on one certificate (MySQL only; SQLite ignores FOR UPDATE). The second waits for the row
 * lock and sees the committed balance.
 */
beforeEach(function (): void {
    $this->committedFixtures = false;
});

afterEach(function (): void {
    if (DB::getDriverName() === 'mysql' && $this->committedFixtures) {
        Artisan::call('migrate:fresh');
    }
});

/**
 * Commits the fixtures, runs `$parent` in an open transaction and the worker beside it; `$then` runs in the same
 * transaction once the worker is waiting.
 *
 * @param  list<int>  $extra  more arguments of the worker
 */
function raceCertificate(object $test, Closure $parent, string $action, int $id, int $amount, array $extra = [], ?Closure $then = null): string
{
    DB::commit();
    $test->committedFixtures = true;

    DB::beginTransaction();
    $parent();

    $child = new Process([PHP_BINARY, base_path('tests/Support/parallel_worker.php'), $action, (string) $id, (string) $amount, ...array_map(strval(...), $extra)], base_path());
    $child->setTimeout(60);
    $child->start();
    usleep(1_500_000);

    expect($child->isRunning())->toBeTrue();

    if ($then !== null) {
        $then();
    }

    DB::commit();
    $child->wait();

    return $child->getOutput();
}

it('lets only one of two concurrent debits spend the same money', function (): void {
    certificatesOn();
    $certificate = issueCertificate();

    $output = raceCertificate($this, fn () => app(CertificateLedger::class)->redeem($certificate->id, 70000), 'certificate-debit', $certificate->id, 70000);

    expect($output)->toBe('REFUSED')
        ->and(GiftCertificate::query()->whereKey($certificate->id)->value('balance'))->toBe('300.00')
        ->and(app(CertificateAudit::class)->broken([$certificate->id]))->toBe([]);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'MySQL only');

it('lets both debits through when the money is enough', function (): void {
    certificatesOn();
    $certificate = issueCertificate();

    $output = raceCertificate($this, fn () => app(CertificateLedger::class)->redeem($certificate->id, 40000), 'certificate-debit', $certificate->id, 60000);

    expect($output)->toBe('OK')
        ->and(GiftCertificate::query()->whereKey($certificate->id)->value('balance'))->toBe('0.00')
        ->and(app(CertificateAudit::class)->broken([$certificate->id]))->toBe([]);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'MySQL only');

it('holds the daily limit between two concurrent issues', function (): void {
    certificatesOn(['certificate_daily_issue_limit' => 1500]);
    $admin = User::factory()->admin()->create();

    $output = raceCertificate($this, fn () => issueCertificate(['amount' => 100000], $admin), 'certificate-issue', $admin->id, 100000);

    expect($output)->toBe('REFUSED')->and(GiftCertificate::query()->count())->toBe(1);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'MySQL only');

it('does not deadlock a raising correction with a debit by the same staff member (NF-152, D-345)', function (): void {
    certificatesOn();
    $admin = User::factory()->admin()->create();
    $certificate = issueCertificate([], $admin);

    // The debit holds the certificate and writes its journal row only after the correction is waiting.
    $output = raceCertificate(
        $this,
        fn () => app(CertificateLedger::class)->lock($certificate->id),
        'certificate-adjust',
        $certificate->id,
        5000,
        [$admin->id, 1],
        fn () => app(CertificateLedger::class)->redeem($certificate->id, 70000, null, $admin->id),
    );

    expect($output)->toBe('OK')
        ->and(GiftCertificate::query()->whereKey($certificate->id)->value('balance'))->toBe('350.00')
        ->and(app(CertificateAudit::class)->broken([$certificate->id]))->toBe([]);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'MySQL only');
