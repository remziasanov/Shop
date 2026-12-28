<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/security.php';

use App\Enums\AuditAction;
use App\Enums\SignInIpMode;
use App\Enums\StaffSignInReason;
use App\Enums\StaffSignInResult;
use App\Exceptions\StaffAccessException;
use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\MySecurity;
use App\Filament\Resources\StaffSignIns\Pages\ListStaffSignIns;
use App\Filament\Resources\StaffSignIns\StaffSignInResource;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Jobs\TrimSignInAddresses;
use App\Mail\StaffSecurityNoticeMail;
use App\Models\AdminAuditEntry;
use App\Models\StaffSignIn;
use App\Services\System\Cleanup;
use App\Services\Users\SecuritySettingsWriter;
use App\Services\Users\StaffAccountService;
use App\Services\Users\StaffLoginLockout;
use App\Services\Users\StaffSessions;
use App\Services\Users\StaffSignInJournal;
use App\Settings\SecuritySettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function (): void {
    Mail::fake();
});

function signInJournalOn(array $values = []): void
{
    securitySettings($values + ['sign_in_journal_enabled' => true, 'sign_in_journal_seen' => true]);
}

/** One attempt of the login page; Filament's own limit of 5 a minute is moved out of the way. */
function signInAttempt(string $email, string $password = 'password', ?string $device = null)
{
    app(RateLimiter::class)->clear('livewire-rate-limiter:'.sha1(Login::class.'|authenticate|'.request()->ip()));

    $livewire = $device === null ? Livewire::getFacadeRoot() : Livewire::withCookies([StaffSignInJournal::COOKIE => $device]);

    return $livewire->test(Login::class)->set('data.email', $email)->set('data.password', $password)->call('authenticate');
}

/* LJ-01 and the state «everything off» */

it('records nothing, sets no cookie and keeps no counters while everything is off (LJ-01, NF-163)', function () {
    $user = securityAdmin();
    DB::enableQueryLog();
    signInAttempt($user->email, 'wrong-password')->assertHasErrors('data.email');
    signInAttempt($user->email)->assertHasNoErrors();
    $queries = collect(DB::getQueryLog())->pluck('query')->implode("\n");

    expect(Auth::guard('web')->check())->toBeTrue()
        ->and($queries)->not->toContain('staff_sign_ins')
        ->and(StaffSignIn::query()->count())->toBe(0)
        ->and(cookie()->queued(StaffSignInJournal::COOKIE))->toBeNull()
        ->and(StaffSignInResource::canViewAny())->toBeFalse()
        ->and(MySecurity::canAccess())->toBeFalse();
});

it('keeps the menu item of the journal after it is switched off again (LJ-01)', function () {
    $admin = securityAdmin();
    $this->actingAs($admin);
    $writer = app(SecuritySettingsWriter::class);

    $writer->save($admin, ['sign_in_journal_enabled' => true]);
    $writer->save($admin, ['sign_in_journal_enabled' => false]);

    expect(app(SecuritySettings::class)->sign_in_journal_seen)->toBeTrue()
        ->and(StaffSignInResource::canViewAny())->toBeTrue();
    $this->get(StaffSignInResource::getUrl())->assertOk();
    $this->actingAs(staffWith(['orders.view']))->get(StaffSignInResource::getUrl())->assertForbidden();
});

/* LJ-02, LJ-03, LJ-07 */

it('records success and every kind of failure without passwords, codes or typed addresses (LJ-03, LJ-07)', function () {
    signInJournalOn(['two_factor_enabled' => true]);
    $user = securityAdmin();
    ['secret' => $secret] = giveSecondStep($user);
    $inactive = securityAdmin(['is_active' => false]);
    Log::spy();

    signInAttempt('unknown-person@example.test', 'very-secret-password');
    signInAttempt($user->email, 'very-secret-password');
    signInAttempt($inactive->email);
    signInAttempt($user->email)->set('data.multiFactor.app.code', '000000')->call('authenticate');
    signInAttempt($user->email)->set('data.multiFactor.app.useRecoveryCode', true)->set('data.multiFactor.app.recoveryCode', 'wrong-recovery-code')->call('authenticate');
    $code = otp($secret);
    signInAttempt($user->email)->set('data.multiFactor.app.code', $code)->call('authenticate')->assertHasNoErrors();

    $lines = StaffSignIn::query()->orderBy('id')->get();
    expect($lines->pluck('reason')->all())->toBe([
        StaffSignInReason::Unknown, StaffSignInReason::PasswordMismatch, StaffSignInReason::Inactive,
        StaffSignInReason::Code, StaffSignInReason::RecoveryCode, null,
    ])->and($lines->last()->result)->toBe(StaffSignInResult::Success)
        ->and($lines->last()->method->value)->toBe('code')
        ->and($lines->first()->user_id)->toBeNull()
        ->and($lines->first()->login_hash)->toBe(StaffSignInJournal::loginHash('Unknown-Person@example.test'));

    $dump = json_encode(DB::table('staff_sign_ins')->get());
    expect($dump)->not->toContain('very-secret-password')->not->toContain('unknown-person')
        ->not->toContain($code)->not->toContain('wrong-recovery-code')->not->toContain($secret);
    Log::shouldNotHaveReceived('warning');
});

it('never lets a failing journal break the sign-in (LJ-03)', function () {
    signInJournalOn();
    $user = securityAdmin();
    Schema::drop('staff_sign_ins');

    signInAttempt($user->email)->assertHasNoErrors();

    expect(Auth::guard('web')->id())->toBe($user->id);
});

it('records a session restored by «remember me» once (LJ-03)', function () {
    signInJournalOn();
    $user = securityAdmin();
    $user->forceFill(['remember_token' => str_repeat('b', 60)])->save();
    $guard = Auth::guard('web');
    $cookie = $user->id.'|'.$user->getRememberToken().'|'.$guard->hashPasswordForCookie($user->password);

    $this->withCookie($guard->getRecallerName(), $cookie)->get('/admin')->assertOk();
    $this->get('/admin')->assertOk();

    expect(StaffSignIn::query()->count())->toBe(1)
        ->and(StaffSignIn::query()->sole()->method->value)->toBe('remember');
});

/* LJ-04, LJ-05 */

it('keeps the address as the mode says and trims old lines (LJ-04)', function () {
    expect(StaffSignInJournal::maskIp('203.0.113.77', SignInIpMode::Full))->toBe('203.0.113.77')
        ->and(StaffSignInJournal::maskIp('203.0.113.77', SignInIpMode::Masked))->toBe('203.0.113.0')
        ->and(StaffSignInJournal::maskIp('2001:db8:1:2:3:4:5:6', SignInIpMode::Masked))->toBe('2001:db8:1::')
        ->and(StaffSignInJournal::maskIp('203.0.113.77', SignInIpMode::None))->toBeNull();

    signInJournalOn(['sign_in_ip_mode' => SignInIpMode::Masked]);
    $line = StaffSignIn::factory()->create(['ip' => '203.0.113.77']);
    (new TrimSignInAddresses)->handle(app(SecuritySettings::class));

    expect($line->refresh()->ip)->toBe('203.0.113.0');
});

it('removes lines past their term in shop:cleanup and asks nothing while the journal never ran (LJ-05)', function () {
    $old = StaffSignIn::factory()->create(['created_at' => now()->subDays(91)]);
    $new = StaffSignIn::factory()->create(['created_at' => now()->subDays(89)]);

    DB::enableQueryLog();
    app(Cleanup::class)->run(microtime(true) + 45);
    expect(collect(DB::getQueryLog())->pluck('query')->implode(' '))->not->toContain('staff_sign_ins');

    signInJournalOn();
    $summary = app(Cleanup::class)->run(microtime(true) + 45);

    expect($summary['sign_ins'])->toBe(1)
        ->and(StaffSignIn::query()->pluck('id')->all())->toBe([$new->id]);
});

it('keeps the lines of a deleted staff member without the person (LJ-05)', function () {
    $user = staffWith(['orders.view']);
    $line = StaffSignIn::factory()->create(['user_id' => $user->id]);

    app(StaffAccountService::class)->delete($user, securityAdmin());

    expect($line->refresh()->user_id)->toBeNull();
});

/* LJ-06, LJ-08, LJ-09 */

it('shows the list with a summary and filters, and the own sign-ins without the right (LJ-06)', function () {
    signInJournalOn();
    $admin = securityAdmin();
    $manager = staffWith(['orders.view']);
    $mine = StaffSignIn::factory()->create(['user_id' => $manager->id]);
    $failed = StaffSignIn::factory()->create(['result' => StaffSignInResult::Failed, 'reason' => StaffSignInReason::PasswordMismatch]);

    $this->actingAs($admin);
    Livewire::test(ListStaffSignIns::class)
        ->assertCanSeeTableRecords([$mine, $failed])
        ->assertSee(__('security.journal.summary', ['failed' => 1, 'locked' => 0, 'new' => 0]))
        ->filterTable('result', 'failed')
        ->assertCanSeeTableRecords([$failed])->assertCanNotSeeTableRecords([$mine]);

    $this->actingAs($manager)->get(MySecurity::getUrl())->assertOk()->assertSee('data-sign-in="'.$mine->id.'"', false)
        ->assertDontSee('data-sign-in="'.$failed->id.'"', false);
});

it('knows a device by its cookie on the path / and tells about a new one (LJ-08, LJ-09)', function () {
    signInJournalOn(['new_device_notice' => true]);
    $user = securityAdmin();

    signInAttempt($user->email)->assertHasNoErrors();
    $cookie = cookie()->queued(StaffSignInJournal::COOKIE);
    expect($cookie->getPath())->toBe('/')
        ->and($cookie->isHttpOnly())->toBeTrue()
        ->and(StaffSignIn::query()->sole()->new_device)->toBeTrue();
    // The very first sign-in of an account sends nothing.
    Mail::assertNothingSent();

    Auth::guard('web')->logout();
    cookie()->flushQueuedCookies();
    signInAttempt($user->email, device: $cookie->getValue())->assertHasNoErrors();
    expect(StaffSignIn::query()->latest('id')->first()->new_device)->toBeFalse()
        ->and(cookie()->queued(StaffSignInJournal::COOKIE))->toBeNull();
    Mail::assertNothingSent();

    // Another staff member in the same browser is on a new device; the cookie stays.
    Auth::guard('web')->logout();
    $other = securityAdmin();
    signInAttempt($other->email, device: $cookie->getValue());
    expect(StaffSignIn::query()->latest('id')->first()->new_device)->toBeTrue();

    // A browser the account never used.
    Auth::guard('web')->logout();
    cookie()->flushQueuedCookies();
    signInAttempt($user->email, device: str_repeat('f', 64))->assertHasNoErrors();
    expect(StaffSignIn::query()->latest('id')->first()->new_device)->toBeTrue();

    Mail::assertSent(StaffSecurityNoticeMail::class, function (StaffSecurityNoticeMail $mail) use ($user): bool {
        return $mail->hasTo($user->email) && ! str_contains($mail->plainText(), 'http');
    });
    Mail::assertSent(StaffSecurityNoticeMail::class, 1);
});

/* LJ-10, LJ-11 */

it('closes an account after the limit with one message for any login and opens by itself (LJ-10)', function () {
    signInJournalOn(['lockout_enabled' => true, 'lockout_attempts' => 5, 'lockout_by_network' => false]);
    $user = securityAdmin();

    foreach ([$user->email, 'ghost@example.test'] as $email) {
        foreach (range(1, 5) as $i) {
            signInAttempt($email, 'wrong-password')->assertHasErrors('data.email');
        }
    }

    $locked = __('security.errors.locked', ['minutes' => 15]);
    expect(signInAttempt($user->email)->errors()->first('data.email'))->toBe($locked)
        ->and(signInAttempt('ghost@example.test', 'wrong-password')->errors()->first('data.email'))->toBe($locked)
        ->and(Auth::guard('web')->check())->toBeFalse();

    signInAttempt($user->email);
    expect(StaffSignIn::query()->where('result', 'locked')->where('login_hash', StaffSignInJournal::loginHash($user->email))->count())->toBe(1);

    $this->travel(16)->minutes();
    signInAttempt($user->email)->assertHasNoErrors();
    expect(Auth::guard('web')->id())->toBe($user->id);
});

it('resets the count of an account with a success (LJ-10)', function () {
    securitySettings(['lockout_enabled' => true, 'lockout_attempts' => 5, 'lockout_by_network' => false]);
    $user = securityAdmin();

    foreach (range(1, 4) as $i) {
        signInAttempt($user->email, 'wrong-password');
    }

    signInAttempt($user->email)->assertHasNoErrors();
    Auth::guard('web')->logout();

    foreach (range(1, 4) as $i) {
        signInAttempt($user->email, 'wrong-password');
    }

    signInAttempt($user->email)->assertHasNoErrors();
});

it('counts the network unless it is switched off (LJ-11)', function () {
    securitySettings(['lockout_enabled' => true, 'lockout_attempts' => 5]);
    $user = securityAdmin();

    foreach (range(1, 5) as $i) {
        signInAttempt('nobody'.$i.'@example.test', 'wrong-password');
    }

    signInAttempt($user->email)->assertHasErrors('data.email');

    securitySettings(['lockout_by_network' => false]);
    signInAttempt($user->email)->assertHasNoErrors();
});

it('lets a known device in while the account is locked for others (LJ-11)', function () {
    signInJournalOn(['lockout_enabled' => true, 'lockout_attempts' => 5, 'lockout_by_network' => false]);
    $user = securityAdmin();
    signInAttempt($user->email)->assertHasNoErrors();
    $device = cookie()->queued(StaffSignInJournal::COOKIE)->getValue();
    Auth::guard('web')->logout();
    cookie()->flushQueuedCookies();

    foreach (range(1, 6) as $i) {
        signInAttempt($user->email, 'wrong-password');
    }

    signInAttempt($user->email)->assertHasErrors('data.email');

    signInAttempt($user->email, device: $device)->assertHasNoErrors();
    expect(Auth::guard('web')->id())->toBe($user->id);
});

it('counts before the check, so parallel attempts cannot pass the limit (LJ-11)', function () {
    securitySettings(['lockout_enabled' => true, 'lockout_attempts' => 5, 'lockout_by_network' => false]);
    $lockout = app(StaffLoginLockout::class);

    $attempts = array_map(fn () => $lockout->begin('a@example.test'), range(1, 8));

    expect(collect($attempts)->filter(fn ($a) => $a->refused === null))->toHaveCount(5);
});

it('counts wrong codes toward the lockout (LJ-10)', function () {
    securitySettings(['two_factor_enabled' => true, 'lockout_enabled' => true, 'lockout_attempts' => 5, 'lockout_by_network' => false]);
    $user = securityAdmin();
    giveSecondStep($user);

    foreach (range(1, 5) as $i) {
        signInAttempt($user->email)->set('data.multiFactor.app.code', '000000')->call('authenticate');
    }

    signInAttempt($user->email)->assertHasErrors('data.email');
});

it('lifts a lock from the user list only with the right (LJ-10)', function () {
    securitySettings(['lockout_enabled' => true, 'lockout_attempts' => 5]);
    $target = staffWith(['orders.view']);

    foreach (range(1, 6) as $i) {
        signInAttempt($target->email, 'wrong-password');
    }

    expect(app(StaffLoginLockout::class)->isLocked($target))->toBeTrue()
        ->and(fn () => app(StaffLoginLockout::class)->unlock(staffWith(['users.update']), $target))->toThrow(AuthorizationException::class);

    $this->actingAs(securityAdmin());
    Livewire::test(ListUsers::class)->callTableAction('unlockSignIn', $target)->assertHasNoTableActionErrors();

    expect(app(StaffLoginLockout::class)->isLocked($target))->toBeFalse()
        ->and(AdminAuditEntry::query()->where('action', AuditAction::StaffUnlocked->value)->count())->toBe(1);
    signInAttempt($target->email)->assertHasNoErrors();
});

/* LJ-12 */

it('asks a code to weaken the lockout or the journal only when its switch says so (LJ-12)', function () {
    signInJournalOn(['lockout_enabled' => true]);
    $admin = securityAdmin();
    $writer = app(SecuritySettingsWriter::class);

    // Off by default: no code needed.
    $writer->save($admin, ['lockout_attempts' => 20]);

    expect(fn () => $writer->save($admin, ['lockout_changes_need_code' => true]))->toThrow(ValidationException::class);

    securitySettings(['two_factor_enabled' => true]);
    ['secret' => $secret] = giveSecondStep($admin);
    $writer->save($admin, ['lockout_changes_need_code' => true]);

    foreach ([['lockout_enabled' => false], ['lockout_attempts' => 30], ['lockout_minutes' => 5], ['sign_in_journal_enabled' => false], ['sign_in_ip_mode' => 'none'], ['sign_in_retention_days' => 30], ['lockout_by_network' => false], ['lockout_changes_need_code' => false]] as $change) {
        expect(fn () => $writer->save($admin, $change))->toThrow(StaffAccessException::class);
    }

    $writer->save($admin, ['lockout_attempts' => 5]);
    $writer->save($admin, ['lockout_enabled' => false], otp($secret));

    expect(app(SecuritySettings::class)->lockout_enabled)->toBeFalse();
});

/* LJ-13 */

it('ends every other session and the «remember me» cookies (LJ-13)', function () {
    signInJournalOn();
    $user = securityAdmin();
    $token = $user->remember_token;
    signInAttempt($user->email)->assertHasNoErrors();

    // Another browser ends them all.
    app(StaffSessions::class)->end($user->fresh());
    Auth::forgetGuards();

    $this->get('/admin')->assertRedirect(route('filament.admin.auth.login'));
    expect(Auth::guard('web')->check())->toBeFalse()
        ->and($user->refresh()->remember_token)->not->toBe($token);
});

it('keeps the current session of the person who ends them (LJ-13)', function () {
    signInJournalOn();
    $user = securityAdmin();
    $this->actingAs($user);

    Livewire::test(MySecurity::class)->callAction('endSessions', ['password' => 'password'])->assertHasNoActionErrors();

    $this->get('/admin')->assertOk();
    expect($user->refresh()->sessions_ended_at)->not->toBeNull();
});

it('lets another staff member end them only with the right and a reason (LJ-13)', function () {
    signInJournalOn();
    $target = staffWith(['orders.view']);
    $sessions = app(StaffSessions::class);

    expect(fn () => $sessions->endByStaff(staffWith(['users.update']), $target, 'x'))->toThrow(AuthorizationException::class)
        ->and(fn () => $sessions->endByStaff(staffWith(['staff_sign_ins.manage']), securityAdmin(), 'x'))->toThrow(StaffAccessException::class);

    $this->actingAs(securityAdmin());
    Livewire::test(ListUsers::class)->callTableAction('endSessions', $target, ['reason' => 'Shared computer'])->assertHasNoTableActionErrors();

    expect($target->refresh()->sessions_ended_at)->not->toBeNull()
        ->and(AdminAuditEntry::query()->where('action', AuditAction::StaffSessionsEnded->value)->sole()->data['reason'])->toBe('Shared computer');
});

it('ends the sessions when the password changes or the account is switched off (LJ-13)', function () {
    $admin = securityAdmin();
    $target = staffWith(['orders.view']);

    app(StaffAccountService::class)->update($target, ['password' => 'a-new-long-password'], $admin);
    $first = $target->refresh()->sessions_ended_at;
    app(StaffAccountService::class)->update($target, ['is_active' => false], $admin);

    expect($first)->not->toBeNull()
        ->and($target->refresh()->sessions_ended_at->greaterThan($first))->toBeTrue();
});
