<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/security.php';

use App\Enums\StaffSignInReason;
use App\Filament\Pages\Auth\Login;
use App\Mail\StaffSecurityNoticeMail;
use App\Models\StaffSignIn;
use App\Models\User;
use App\Services\Users\StaffCodeLimit;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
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

    codeStep($user, $google->oathTotp($secret, $google->getTimestamp() - $steps));

    expect(Auth::guard('web')->check())->toBe($accepted);
})->with([[1, true], [2, false], [-2, false]]);

it('refuses every code after twenty wrong ones in an hour, whatever the lockout says (TF-05)', function (bool $lockout) {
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
    codeStep($user, $codes[0], recovery: true);

    expect(Auth::guard('web')->check())->toBeFalse()
        ->and(app(StaffCodeLimit::class)->reached($user))->toBeTrue()
        ->and($user->refresh()->getAppAuthenticationRecoveryCodes())->toHaveCount(8);

    $this->travel(61)->minutes();
    codeStep($user, otp($secret));
    expect(Auth::guard('web')->id())->toBe($user->id);
})->with([false, true]);

it('does not count a right code (TF-05)', function () {
    $user = securityAdmin();
    ['secret' => $secret] = giveSecondStep($user);

    codeStep($user, otp($secret));

    expect((int) Illuminate\Support\Facades\RateLimiter::attempts('staff-code-fail:'.$user->id))->toBe(0);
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
