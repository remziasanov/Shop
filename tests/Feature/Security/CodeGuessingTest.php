<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/security.php';

use App\Enums\StaffSignInReason;
use App\Filament\Pages\Auth\Login;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Mail\StaffSecurityNoticeMail;
use App\Models\StaffSignIn;
use App\Models\User;
use App\Services\Users\StaffCodeLimit;
use App\Services\Users\StaffSecurityContext;
use App\Services\Users\StaffTwoFactor;
use Filament\Auth\Pages\PasswordReset\ResetPassword;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter as Limits;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

beforeEach(function (): void {
    Mail::fake();
    securitySettings(['two_factor_enabled' => true]);
});

/** The password step, then one code (or recovery code) at the second step. */
function codeStep(User $user, string $code, bool $recovery = false)
{
    $page = Livewire::test(Login::class)->set('data.email', $user->email)->set('data.password', 'password')->call('authenticate');

    if ($recovery) {
        $page->set('data.multiFactor.app.useRecoveryCode', true)->set('data.multiFactor.app.recoveryCode', $code);
    } else {
        $page->set('data.multiFactor.app.code', $code);
    }

    return $page->call('authenticate');
}

it('accepts a code one step old and refuses one two steps old (TF-03)', function (int $steps, bool $accepted) {
    $user = securityAdmin();
    ['secret' => $secret] = giveSecondStep($user);
    $google = app(Google2FA::class);
    // The app codes follow the real clock in 30-second windows: a check that falls into the next window would see the
    // code one step closer (two ahead becomes one ahead and is accepted), so the code is made well inside a window.
    while (time() % 30 >= 25) {
        usleep(200_000);
    }

    codeStep($user, $google->oathTotp($secret, $google->getTimestamp() - $steps));

    expect(Auth::guard('web')->check())->toBe($accepted);
})->with([[1, true], [2, false], [-2, false]]);

it('refuses every app code after twenty wrong ones in an hour, whatever the lockout says (TF-05)', function (bool $lockout) {
    securitySettings(['lockout_enabled' => $lockout, 'lockout_attempts' => 50, 'lockout_by_network' => false]);
    $user = securityAdmin();
    ['secret' => $secret, 'codes' => $codes] = giveSecondStep($user);

    foreach (range(1, 4) as $batch) {
        foreach (range(1, 5) as $i) {
            codeStep($user, '000000');
        }

        $this->travel(61)->seconds();
    }

    codeStep($user, otp($secret));

    expect(Auth::guard('web')->check())->toBeFalse()
        ->and(app(StaffCodeLimit::class)->reached($user))->toBeTrue();

    // A recovery code is not limited: the owner gets in while the app codes are closed (the counter stays).
    codeStep($user, $codes[0], recovery: true);
    expect(Auth::guard('web')->id())->toBe($user->id)
        ->and($user->refresh()->getAppAuthenticationRecoveryCodes())->toHaveCount(7)
        ->and(app(StaffCodeLimit::class)->reached($user))->toBeTrue();
    Auth::guard('web')->logout();

    $this->travel(61)->minutes();
    codeStep($user, otp($secret));
    expect(Auth::guard('web')->id())->toBe($user->id);
})->with([false, true]);

it('does not count a right code (TF-05)', function () {
    $user = securityAdmin();
    ['secret' => $secret] = giveSecondStep($user);

    codeStep($user, otp($secret));

    expect((int) Limits::attempts('staff-code-fail:'.$user->id))->toBe(0);
});

it('tells the staff member once after five wrong codes and writes it to the journal (TF-05)', function () {
    securitySettings(['sign_in_journal_enabled' => true]);
    $user = securityAdmin();
    giveSecondStep($user);

    foreach (range(1, 4) as $i) {
        codeStep($user, '000000');
    }

    Mail::assertNotSent(StaffSecurityNoticeMail::class, fn (StaffSecurityNoticeMail $mail): bool => $mail->notice->value === 'code_guessing');

    $this->travel(61)->seconds();
    foreach (range(1, 4) as $i) {
        codeStep($user, '000000');
    }

    Mail::assertSent(StaffSecurityNoticeMail::class, fn (StaffSecurityNoticeMail $mail): bool => $mail->notice->value === 'code_guessing' && $mail->hasTo($user->email));
    expect(collect(Mail::sent(StaffSecurityNoticeMail::class))->filter(fn ($mail) => $mail->notice->value === 'code_guessing'))->toHaveCount(1)
        ->and(StaffSignIn::query()->where('reason', StaffSignInReason::ManyCodes->value)->count())->toBe(1);
});

it('keeps one counter for every spelling of an e-mail MySQL treats as the account (LJ-11)', function () {
    securitySettings(['two_factor_enabled' => false, 'lockout_enabled' => true, 'lockout_attempts' => 16, 'lockout_by_network' => false, 'sign_in_journal_enabled' => true]);
    $user = securityAdmin(['email' => 'owner@example.test']);
    $try = function (string $email, string $password) {
        app(RateLimiter::class)->clear('livewire-rate-limiter:'.sha1(Login::class.'|authenticate|'.request()->ip()));

        return Livewire::test(Login::class)->set('data.email', $email)->set('data.password', $password)->call('authenticate');
    };

    foreach (['owner@example.test', 'ówner@example.test', 'öwner@example.test', 'ownér@example.test'] as $spelling) {
        foreach (range(1, 4) as $i) {
            $try($spelling, 'wrong-password');
        }
    }

    $try('òwner@example.test', 'password')->assertHasErrors('data.email');

    expect(Auth::guard('web')->check())->toBeFalse()
        ->and(StaffSignIn::query()->where('user_id', $user->id)->where('result', 'locked')->count())->toBe(1)
        ->and(StaffSignIn::query()->distinct()->pluck('login_hash'))->toHaveCount(1);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'MySQL only');

it('lets a recovery code in while the five a minute of the second step are used up (TF-05)', function () {
    $user = securityAdmin();
    ['codes' => $codes] = giveSecondStep($user);

    foreach (range(1, 7) as $i) {
        codeStep($user, '000000');
    }

    // The same minute; only Filament's own limit of the password step (per address) is moved out of the way, as the
    // owner comes from another address.
    app(RateLimiter::class)->clear('livewire-rate-limiter:'.sha1(Login::class.'|authenticate|'.request()->ip()));
    codeStep($user, $codes[0], recovery: true);

    expect(Auth::guard('web')->id())->toBe($user->id);
});

it('counts every code of the login challenge and refuses a check without an account (TF-05)', function () {
    $user = securityAdmin();
    ['secret' => $secret] = giveSecondStep($user);

    codeStep($user, '000000');
    codeStep($user, '000000');
    expect((int) Limits::attempts('staff-code-fail:'.$user->id))->toBe(2);

    app()->forgetScopedInstances();
    expect(panelProvider()->verifyCode(otp($secret), $secret))->toBeFalse();

    app(StaffSecurityContext::class)->challengeUser = $user;
    expect(panelProvider()->verifyCode(otp($secret), $secret))->toBeTrue();
});

it('opens the codes again with a reset and with «Снять блокировку» (TF-14, LJ-10)', function (string $way) {
    $actor = securityAdmin();
    ['codes' => $actorCodes] = giveSecondStep($actor);
    $user = staffWith(['orders.view']);
    ['secret' => $secret] = giveSecondStep($user);
    $limit = app(StaffCodeLimit::class);

    foreach (range(1, 20) as $i) {
        $limit->attempt($user, fn (): bool => false);
    }

    expect($limit->reached($user))->toBeTrue();
    $this->actingAs($actor);

    match ($way) {
        'console' => Artisan::call('shop:2fa-reset', ['email' => $user->email, '--force' => true]),
        'staff' => app(StaffTwoFactor::class)->resetByStaff($actor, $user, 'Phone lost', $actorCodes[0]),
        'unlock' => Livewire::test(ListUsers::class)->callTableAction('unlockSignIn', $user)->assertHasNoTableActionErrors(),
    };

    expect($limit->reached($user))->toBeFalse()
        ->and(Cache::has('staff-code-notice:'.$user->id))->toBeFalse();
})->with(['console', 'staff', 'unlock']);

it('keeps the count over a password reset (TF-05)', function () {
    $user = securityAdmin();
    giveSecondStep($user);
    app(StaffCodeLimit::class)->attempt($user, fn (): bool => false);

    Livewire::test(ResetPassword::class, ['email' => $user->email, 'token' => Password::broker('users')->createToken($user)])
        ->set('password', 'another-password-1')->set('passwordConfirmation', 'another-password-1')->call('resetPassword');

    expect((int) Limits::attempts('staff-code-fail:'.$user->id))->toBe(1);
});
