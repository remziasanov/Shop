<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/security.php';

use App\Enums\AuditAction;
use App\Enums\StaffSignInReason;
use App\Enums\StaffSignInResult;
use App\Models\AdminAuditEntry;
use App\Models\StaffSignIn;
use App\Services\Users\StaffSignInJournal;
use App\Support\AtomicRateLimiter;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\Process\Process;

/**
 * NF-172: two PHP processes on one account (MySQL only; SQLite ignores FOR UPDATE). The processes share the counters
 * and the locks through a file cache of their own, as on the hosting.
 */
beforeEach(function (): void {
    $this->committedFixtures = false;
    $this->cacheDir = sys_get_temp_dir().'/shop-security-'.getmypid().'-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($this->cacheDir);

    config(['cache.default' => 'file', 'cache.stores.file.path' => $this->cacheDir, 'cache.stores.file.lock_path' => $this->cacheDir]);
    Cache::forgetDriver('file');
    app()->forgetInstance(CacheRateLimiter::class);
    RateLimiter::clearResolvedInstances();
});

afterEach(function (): void {
    File::deleteDirectory($this->cacheDir);

    if (DB::getDriverName() === 'mysql' && $this->committedFixtures) {
        Artisan::call('migrate:fresh');
    }
});

/**
 * @param  list<string>  $arguments
 */
function securityWorker(string $cacheDir, array $arguments): Process
{
    $process = new Process([PHP_BINARY, base_path('tests/Support/parallel_worker.php'), ...$arguments], base_path(), ['SECURITY_CACHE_DIR' => $cacheDir]);
    $process->setTimeout(60);
    $process->start();

    return $process;
}

it('lets one of two wrong passwords at the threshold be checked and creates one lock (LJ-11, NF-172)', function (): void {
    securitySettings(['lockout_enabled' => true, 'lockout_attempts' => 5, 'lockout_by_network' => false, 'sign_in_journal_enabled' => true]);
    $user = securityAdmin();
    $hash = StaffSignInJournal::loginHash($user->email);
    $counter = 'staff-login:acc:'.$hash.':0';

    // Four failures already: the next attempt is the last one allowed.
    foreach (range(1, 4) as $i) {
        AtomicRateLimiter::hit($counter, 15 * 60);
    }

    DB::commit();
    $this->committedFixtures = true;

    // Both processes pass the check of the lock and then wait for the counter held here.
    $held = Cache::lock('rate-limit:'.sha1($counter), 30);
    expect($held->get())->toBeTrue();

    $workers = [securityWorker($this->cacheDir, ['staff-login', (string) $user->id]), securityWorker($this->cacheDir, ['staff-login', (string) $user->id])];
    $deadline = microtime(true) + 30;

    while (count(glob($this->cacheDir.'/ready-*') ?: []) < 2 && microtime(true) < $deadline) {
        usleep(20_000);
    }

    usleep(1_200_000);
    expect($workers[0]->isRunning() && $workers[1]->isRunning())->toBeTrue();
    $held->release();

    $outputs = array_map(function (Process $worker): string {
        $worker->wait();

        return $worker->getOutput();
    }, $workers);
    sort($outputs);

    expect($outputs)->toBe(['CHECKED OK', 'LOCKED OK'])
        ->and((int) RateLimiter::attempts($counter))->toBe(6)
        ->and(Cache::get('staff-lock:'.$counter))->toBeGreaterThan(now()->getTimestamp())
        ->and(StaffSignIn::query()->where('result', StaffSignInResult::Failed->value)->where('reason', StaffSignInReason::PasswordMismatch->value)->count())->toBe(1)
        ->and(StaffSignIn::query()->where('result', StaffSignInResult::Locked->value)->where('reason', StaffSignInReason::AccountLocked->value)->count())->toBe(1);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'MySQL only');

it('accepts one recovery code from only one of two processes (TF-05, NF-172)', function (): void {
    securitySettings(['two_factor_enabled' => true]);
    $user = securityAdmin();
    ['codes' => $codes] = giveSecondStep($user);
    DB::commit();
    $this->committedFixtures = true;

    // The parent spends the code and keeps the row of the user locked until it commits.
    DB::beginTransaction();
    expect(panelProvider()->verifyRecoveryCode($codes[0], $user))->toBeTrue();

    $worker = securityWorker($this->cacheDir, ['staff-recovery', (string) $user->id, $codes[0]]);
    usleep(1_500_000);
    expect($worker->isRunning())->toBeTrue();

    DB::commit();
    $worker->wait();

    expect($worker->getOutput())->toBe('REJECTED OK')
        ->and($user->refresh()->getAppAuthenticationRecoveryCodes())->toHaveCount(7)
        ->and(AdminAuditEntry::query()->where('action', AuditAction::TwoFactorRecoveryUsed->value)->count())->toBe(1);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'MySQL only');
