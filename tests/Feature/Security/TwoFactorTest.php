<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/security.php';

use App\Enums\AuditAction;
use App\Enums\StaffTwoFactorScope;
use App\Exceptions\StaffAccessException;
use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\MySecurity;
use App\Filament\Pages\Settings\ManageSecuritySettings;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Http\Middleware\EnsureStaffSecurity;
use App\Mail\StaffSecurityNoticeMail;
use App\Models\AdminAuditEntry;
use App\Models\User;
use App\Services\System\EnvironmentChecker;
use App\Services\Users\PermissionRegistry;
use App\Services\Users\PermissionService;
use App\Services\Users\SecuritySettingsWriter;
use App\Services\Users\StaffTwoFactor;
use App\Services\Users\TwoFactorOverview;
use App\Settings\SecuritySettings;
use Filament\Actions\Http\Middleware\AuthenticateDownload;
use Filament\Auth\Pages\PasswordReset\ResetPassword;
use Filament\Http\Middleware\Authenticate;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Livewire\Livewire;

beforeEach(function (): void {
    Mail::fake();
    securitySettings(['two_factor_enabled' => true]);
});

/** The login page up to the step the input leads to. */
function loginWith(string $email, string $password = 'password')
{
    return Livewire::test(Login::class)->set('data.email', $email)->set('data.password', $password)->call('authenticate');
}

/* TF-01: switched off */

it('asks nobody for a code while the switch is off and keeps the secret (TF-01)', function () {
    $admin = securityAdmin();
    ['secret' => $secret] = giveSecondStep($admin);
    securitySettings(['two_factor_enabled' => false]);

    loginWith($admin->email)->assertHasNoErrors();

    expect(Auth::guard('web')->id())->toBe($admin->id)
        ->and($admin->refresh()->getAppAuthenticationSecret())->toBe($secret)
        ->and(MySecurity::canAccess())->toBeFalse();

    Livewire::test(ListUsers::class)->assertTableColumnHidden('two_factor_state');
    $this->get('/admin')->assertOk()->assertDontSee('data-two-factor-grace', false)->assertDontSee('/admin/my-security', false);
    $this->get('/admin/users/'.$admin->id.'/edit')->assertOk()->assertDontSee(__('security.users.column'));
});

it('grants the six new rights to nobody by default (NF-164)', function () {
    $new = ['settings.security.view', 'settings.security.update', 'users.reset_two_factor', 'staff_sign_ins.view', 'staff_sign_ins.manage', 'cookie_consents.view'];
    $permissions = app(PermissionService::class);
    $manager = User::factory()->manager()->create();

    expect(array_intersect($new, PermissionRegistry::all()))->toHaveCount(6)
        ->and(array_intersect($new, PermissionRegistry::managerDefaults()))->toBe([])
        ->and($permissions->allowsAll(securityAdmin(), $new))->toBeTrue();

    foreach ($new as $permission) {
        expect($permissions->allows($manager, $permission))->toBeFalse()->and(PermissionRegistry::isSensitive($permission))->toBeTrue();
    }
});

it('shows the state on the user card and the hint on an admin level role (TF-06, TF-16)', function () {
    $admin = securityAdmin();
    giveSecondStep($admin);
    $this->actingAs($admin);
    $weak = staffWith(['orders.view']);
    $strong = staffWith(['users.view']);

    $this->get('/admin/users/'.$weak->id.'/edit')->assertOk()->assertSee(__('security.users.column').': '.__('security.users.not_configured'));
    $this->get('/admin/roles/'.$strong->role_id.'/edit')->assertOk()->assertSee(__('security.role_hint'));
    $this->get('/admin/roles/'.$weak->role_id.'/edit')->assertOk()->assertDontSee(__('security.role_hint'));
});

it('leaves the login page without a checkbox change while everything is off (NF-163)', function () {
    securitySettings(['two_factor_enabled' => false]);

    Livewire::test(Login::class)->assertFormFieldIsVisible('remember');
});

/* TF-02: data */

it('stores the secret encrypted, the recovery codes hashed, and hides both (TF-02)', function () {
    $user = securityAdmin();
    ['secret' => $secret, 'codes' => $codes] = giveSecondStep($user);
    $row = DB::table('users')->where('id', $user->id)->first();

    expect($row->app_authentication_secret)->not->toContain($secret)
        ->and($row->app_authentication_recovery_codes)->not->toContain($codes[0])
        ->and($user->getAppAuthenticationRecoveryCodes())->toHaveCount(8)
        ->and($user->getAppAuthenticationRecoveryCodes())->not->toContain($codes[0])
        ->and(json_encode($user->toArray()))->not->toContain('app_authentication')
        ->and($row->two_factor_confirmed_at)->not->toBeNull()
        ->and(json_encode(AdminAuditEntry::query()->get()->toArray()))->not->toContain($secret);

    Mail::assertSent(StaffSecurityNoticeMail::class, function (StaffSecurityNoticeMail $mail) use ($secret, $codes): bool {
        return ! str_contains($mail->plainText(), $secret) && ! str_contains($mail->plainText(), $codes[0]);
    });
});

it('reads an unreadable secret as none without an error (TF-02, TF-12)', function () {
    $user = securityAdmin();
    giveSecondStep($user);
    breakSecret($user);

    expect($user->getAppAuthenticationSecret())->toBeNull();
    Livewire::actingAs(securityAdmin())->test(ListUsers::class)->assertOk();
});

it('writes the two-factor columns only from StaffTwoFactor and the model (TF-02)', function () {
    $writers = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path())) as $file) {
        if ($file->isFile() && $file->getExtension() === 'php' && preg_match("/'app_authentication_(secret|recovery_codes)'\s*=>/", (string) file_get_contents($file->getPathname())) === 1) {
            $writers[] = str_replace(app_path().'/', '', $file->getPathname());
        }
    }

    expect($writers)->toBe(['Services/Users/StaffTwoFactor.php']);
});

/* TF-03 */

it('uses eight recovery codes, an SVG QR code and the shop name (TF-03)', function () {
    $user = securityAdmin();
    $this->actingAs($user);
    $provider = panelProvider();

    expect($provider->getRecoveryCodeCount())->toBe(8)
        ->and($provider->isRecoverable())->toBeTrue()
        ->and($provider->generateQrCodeDataUri($provider->generateSecret()))->toStartWith('data:image/svg+xml;base64,')
        ->and($provider->getBrandName())->not->toBeEmpty()
        ->and($user->getAppAuthenticationHolderName())->toBe($user->email);
});

/* TF-04: the page */

it('sets the second step up only with the password and a right code, then notifies (TF-04, TF-16)', function () {
    $user = securityAdmin();
    $this->actingAs($user);

    $page = Livewire::test(MySecurity::class)->mountAction('setUpAppAuthentication');
    $secret = decrypt($page->instance()->mountedActions[0]['arguments']['encrypted'])['secret'];

    $page->setActionData(['code' => '000000', 'password' => 'password'])->callMountedAction()->assertHasActionErrors(['code']);
    expect($user->refresh()->getAppAuthenticationSecret())->toBeNull();

    $page->setActionData(['code' => otp($secret), 'password' => 'password'])->callMountedAction()->assertHasNoActionErrors();

    expect($user->refresh()->getAppAuthenticationSecret())->toBe($secret)
        ->and($user->two_factor_confirmed_at)->not->toBeNull()
        ->and($user->getAppAuthenticationRecoveryCodes())->toHaveCount(8)
        ->and(AdminAuditEntry::query()->where('action', AuditAction::TwoFactorEnabled->value)->count())->toBe(1);
    Mail::assertSent(StaffSecurityNoticeMail::class, 1);

    $this->get(MySecurity::getUrl())->assertOk()->assertHeaderContains('Cache-Control', 'no-store');
});

it('gives new recovery codes only with the password and a code, and the old ones stop working (TF-04)', function () {
    $user = securityAdmin();
    ['secret' => $secret, 'codes' => $codes] = giveSecondStep($user);
    $old = $user->getAppAuthenticationRecoveryCodes();
    $this->actingAs($user);

    Livewire::test(MySecurity::class)
        ->callAction('regenerateRecoveryCodes', ['password' => 'password', 'code' => '000000'])
        ->assertHasActionErrors(['code']);
    expect($user->refresh()->getAppAuthenticationRecoveryCodes())->toBe($old);

    Livewire::test(MySecurity::class)
        ->callAction('regenerateRecoveryCodes', ['password' => 'password', 'code' => otp($secret)])
        ->assertHasNoActionErrors();

    expect($user->refresh()->getAppAuthenticationRecoveryCodes())->not->toBe($old)
        ->and(panelProvider()->verifyRecoveryCode($codes[0], $user))->toBeFalse()
        ->and(AdminAuditEntry::query()->where('action', AuditAction::TwoFactorRecoveryRegenerated->value)->count())->toBe(1);
});

/* TF-05: the sign-in */

it('creates the session only after the right code, and refuses a repeated code (TF-05)', function () {
    $user = securityAdmin();
    ['secret' => $secret] = giveSecondStep($user);
    $page = loginWith($user->email)->assertHasNoErrors();

    expect(Auth::guard('web')->check())->toBeFalse();
    $page->set('data.multiFactor.app.code', '000000')->call('authenticate')->assertHasErrors('data.multiFactor.app.code');
    expect(Auth::guard('web')->check())->toBeFalse();

    $code = otp($secret);
    $page->set('data.multiFactor.app.code', $code)->call('authenticate')->assertHasNoErrors();
    expect(Auth::guard('web')->id())->toBe($user->id);

    Auth::guard('web')->logout();
    loginWith($user->email)->set('data.multiFactor.app.code', $code)->call('authenticate')->assertHasErrors('data.multiFactor.app.code');
    expect(Auth::guard('web')->check())->toBeFalse();
});

it('accepts each recovery code once and says how many are left (TF-05, TF-16)', function () {
    $user = securityAdmin();
    ['codes' => $codes] = giveSecondStep($user);

    loginWith($user->email)->set('data.multiFactor.app.recoveryCode', $codes[0])->set('data.multiFactor.app.useRecoveryCode', true)
        ->call('authenticate')->assertHasNoErrors()->assertNotified(__('security.recovery.left', ['count' => 7]));

    expect(Auth::guard('web')->id())->toBe($user->id)
        ->and($user->refresh()->getAppAuthenticationRecoveryCodes())->toHaveCount(7)
        ->and(AdminAuditEntry::query()->where('action', AuditAction::TwoFactorRecoveryUsed->value)->count())->toBe(1);

    Auth::guard('web')->logout();
    loginWith($user->email)->set('data.multiFactor.app.useRecoveryCode', true)->set('data.multiFactor.app.recoveryCode', $codes[0])
        ->call('authenticate')->assertHasErrors('data.multiFactor.app.recoveryCode');
    expect(Auth::guard('web')->check())->toBeFalse()
        ->and(panelProvider()->verifyRecoveryCode($codes[0], $user->refresh()))->toBeFalse();
});

it('gives one answer for a wrong password and an unknown e-mail (TF-05)', function () {
    $user = securityAdmin();
    giveSecondStep($user);

    $messages = fn (string $email): array => loginWith($email, 'wrong-password')->errors()->get('data.email');

    expect($messages($user->email))->toBe($messages('nobody@example.test'))->not->toBeEmpty();
});

it('does not sign in by resetting the password (TF-05)', function () {
    $user = securityAdmin();
    giveSecondStep($user);
    $token = Password::broker('users')->createToken($user);

    Livewire::test(ResetPassword::class, ['email' => $user->email, 'token' => $token])
        ->set('password', 'another-password-1')->set('passwordConfirmation', 'another-password-1')->call('resetPassword');

    expect(Auth::guard('web')->check())->toBeFalse();
});

/* TF-06, TF-07 */

it('makes a role admin level by a right of a sensitive section (TF-06)', function (string $permission, bool $adminLevel) {
    $user = staffWith([$permission]);

    expect(app(StaffTwoFactor::class)->isRequiredFor($user))->toBe($adminLevel);
    securitySettings(['two_factor_required_for' => StaffTwoFactorScope::Everyone]);
    expect(app(StaffTwoFactor::class)->isRequiredFor($user))->toBeTrue();
})->with([
    ['users.view', true], ['users.reset_two_factor', true], ['roles.view', true], ['system.view', true],
    ['settings.seo.update', true], ['staff_sign_ins.manage', true],
    ['settings.seo.view', false], ['orders.update', false], ['staff_sign_ins.view', false],
]);

it('keeps the first term after the secret is disabled and the role changes (TF-07)', function () {
    $this->travelTo(now()->startOfSecond());
    $user = securityAdmin();
    app(StaffTwoFactor::class)->gate($user);
    $started = $user->refresh()->two_factor_grace_started_at;

    $this->travel(30)->days();
    $user->forceFill(['role_id' => staffWith(['orders.view'])->role_id])->save();
    giveSecondStep($user);
    app(StaffTwoFactor::class)->storeSecret($user, null);
    $user->forceFill(['role_id' => securityAdmin()->role_id])->save();

    $this->actingAs($user->refresh())->get('/admin')->assertRedirect(MySecurity::getUrl());
    expect($user->refresh()->two_factor_grace_started_at->equalTo($started))->toBeTrue();
});

/* TF-08 */

it('opens only the setup page after the term, and refuses files and JSON (TF-08)', function () {
    securitySettings(['two_factor_grace_days' => 0]);
    $user = securityAdmin();
    $this->actingAs($user);

    $this->get('/admin')->assertRedirect(MySecurity::getUrl());
    $this->get('/admin/users')->assertRedirect(MySecurity::getUrl());
    $this->getJson('/admin')->assertForbidden();
    $this->get('/admin/import/template')->assertForbidden();
    $this->get(MySecurity::getUrl())->assertOk();
});

it('refuses Livewire updates of other pages and of other components after the term (TF-08)', function () {
    $user = securityAdmin();
    ['secret' => $secret] = giveSecondStep($user);
    $this->actingAs($user);

    $snapshot = function (string $url): string {
        $html = $this->get($url)->assertOk()->getContent();
        preg_match_all('/wire:snapshot="([^"]+)"/', (string) $html, $matches);

        foreach ($matches[1] as $value) {
            $decoded = html_entity_decode($value, ENT_QUOTES);

            if (str_contains($decoded, 'ListUsers') || str_contains($decoded, 'MySecurity')) {
                return $decoded;
            }
        }

        throw new RuntimeException('No page snapshot.');
    };
    $users = $snapshot('/admin/users');
    $own = $snapshot(MySecurity::getUrl());

    // The secret is gone and the term is over: the pages loaded before must not work.
    DB::table('users')->where('id', $user->id)->update(['app_authentication_secret' => null, 'two_factor_grace_started_at' => now()->subYear()]);
    Auth::guard('web')->setUser($user->refresh());

    $update = fn (string $state) => $this->withHeader('X-Livewire', '1')->postJson(Livewire::getUpdateUri(), ['components' => [['snapshot' => $state, 'updates' => [], 'calls' => []]]]);

    $update($users)->assertForbidden();
    $update($own)->assertOk();
    // A component of another page cannot ride along with the setup page.
    $this->withHeader('X-Livewire', '1')->postJson(Livewire::getUpdateUri(), ['components' => [
        ['snapshot' => $own, 'updates' => [], 'calls' => []],
        ['snapshot' => $users, 'updates' => [], 'calls' => []],
    ]])->assertForbidden();
});

/* TF-09 */

it('puts EnsureStaffSecurity on every admin route (TF-09)', function () {
    $public = ['filament.admin.auth.login', 'filament.admin.auth.password-reset.request', 'filament.admin.auth.password-reset.reset'];
    $admin = trim((string) config('shop.admin_path'), '/');
    $router = app('router');
    $checked = 0;

    foreach ($router->getRoutes() as $route) {
        $middleware = $router->gatherRouteMiddleware($route);
        $underAdmin = $route->uri() === $admin || str_starts_with($route->uri(), $admin.'/');
        $authenticated = collect($middleware)->contains(fn ($m): bool => is_string($m)
            && (is_a(explode(':', $m)[0], Authenticate::class, true)
                || $m === AuthenticateDownload::class));

        if ((! $underAdmin && ! $authenticated) || in_array($route->getName(), $public, true)) {
            continue;
        }

        $checked++;
        expect(in_array(EnsureStaffSecurity::class, $middleware, true))->toBeTrue('route '.$route->uri());
    }

    expect($checked)->toBeGreaterThan(40);
});

/* TF-10 */

it('does not let a person disable a mandatory second step (TF-10)', function () {
    $user = securityAdmin();
    giveSecondStep($user);
    $this->actingAs($user);

    Livewire::test(MySecurity::class)->assertActionHidden('disableAppAuthentication');
    expect(fn () => app(StaffTwoFactor::class)->storeSecret($user, null))->toThrow(AuthorizationException::class)
        ->and($user->refresh()->getAppAuthenticationSecret())->not->toBeNull();

    $manager = staffWith(['orders.view']);
    ['secret' => $secret] = giveSecondStep($manager);
    $this->actingAs($manager);

    Livewire::test(MySecurity::class)->callAction('disableAppAuthentication', ['password' => 'password', 'code' => otp($secret)])->assertHasNoActionErrors();
    expect($manager->refresh()->getAppAuthenticationSecret())->toBeNull()
        ->and($manager->two_factor_confirmed_at)->toBeNull();
});

it('replaces the device only with a code of the old one, which works until then (TF-10)', function () {
    $user = securityAdmin();
    ['secret' => $old, 'codes' => $codes] = giveSecondStep($user);
    $this->actingAs($user);

    $page = Livewire::test(MySecurity::class)->mountAction('replaceAppAuthentication');
    $new = decrypt($page->instance()->mountedActions[0]['arguments']['encrypted'])['secret'];

    $page->setActionData(['password' => 'password', 'code' => '000000', 'newCode' => otp($new)])->callMountedAction()->assertHasActionErrors(['code']);
    expect($user->refresh()->getAppAuthenticationSecret())->toBe($old);

    // A wrong new code does not spend the recovery code of the old device.
    $page->setActionData(['password' => 'password', 'code' => '', 'recoveryCode' => $codes[0], 'newCode' => '000000'])->callMountedAction()->assertHasActionErrors(['newCode']);
    expect($user->refresh()->getAppAuthenticationRecoveryCodes())->toHaveCount(8);

    $page->setActionData(['password' => 'password', 'code' => otp($old), 'recoveryCode' => '', 'newCode' => otp($new)])->callMountedAction()->assertHasNoActionErrors();

    expect($user->refresh()->getAppAuthenticationSecret())->toBe($new)
        ->and($user->getAppAuthenticationRecoveryCodes())->toHaveCount(8)
        ->and(AdminAuditEntry::query()->where('action', AuditAction::TwoFactorReplaced->value)->count())->toBe(1);
});

/* TF-11: remember me */

/** The «remember me» cookie the guard would have issued. */
function rememberCookie(User $user): array
{
    $user->forceFill(['remember_token' => $user->remember_token ?: str_repeat('a', 60)])->save();
    $guard = Auth::guard('web');

    return [$guard->getRecallerName(), $user->id.'|'.$user->getRememberToken().'|'.$guard->hashPasswordForCookie($user->password)];
}

it('has no checkbox at 0 days and ignores a submitted value (TF-11)', function () {
    $user = securityAdmin();

    Livewire::test(Login::class)->assertFormFieldIsHidden('remember');
    Livewire::test(Login::class)->set('data.email', $user->email)->set('data.password', 'password')->set('data.remember', true)->call('authenticate');

    expect(Auth::guard('web')->check())->toBeTrue()
        ->and(cookie()->queued(Auth::guard('web')->getRecallerName()))->toBeNull();
});

it('ends a session restored from a cookie at 0 days (TF-11)', function () {
    $user = securityAdmin();
    [$name, $value] = rememberCookie($user);
    Auth::guard('web')->logout();

    [$name, $value] = rememberCookie($user->refresh());

    $this->withCookie($name, $value)->get('/admin')->assertRedirect(route('filament.admin.auth.login'));
    expect(Auth::guard('web')->check())->toBeFalse();
});

it('also ends it when the storefront restored the session first (TF-11)', function () {
    $user = securityAdmin();
    $this->withSession(['staff_via_remember' => true])->actingAs($user)->get('/admin')->assertRedirect(route('filament.admin.auth.login'));
});

it('keeps a cookie session without a code while days are above 0, but not one issued before the setup (TF-11)', function () {
    securitySettings(['remember_days' => 7]);
    $user = securityAdmin();
    [$name, $value] = rememberCookie($user);

    giveSecondStep($user);
    $this->app['auth']->forgetGuards();
    $this->withCookie($name, $value)->get('/admin')->assertRedirect(route('filament.admin.auth.login'));

    [$name, $value] = rememberCookie($user->refresh());
    $this->app['auth']->forgetGuards();
    $this->withCookie($name, $value)->get('/admin')->assertOk();
});

it('gives the cookie the configured number of days (TF-11)', function () {
    securitySettings(['remember_days' => 3]);
    $user = staffWith(['orders.view']);

    Livewire::test(Login::class)->set('data.email', $user->email)->set('data.password', 'password')->set('data.remember', true)->call('authenticate');

    $cookie = cookie()->queued(Auth::guard('web')->getRecallerName());
    expect($cookie)->not->toBeNull()
        ->and($cookie->getMaxAge())->toBeGreaterThan(3 * 86400 - 60)->toBeLessThanOrEqual(3 * 86400);
});

/* TF-12, TF-14 */

it('lets another staff member reset a code and gives a new term (TF-12, TF-14)', function () {
    $actor = securityAdmin();
    ['secret' => $actorSecret] = giveSecondStep($actor);
    $target = securityAdmin();
    giveSecondStep($target);
    $token = $target->remember_token;
    $this->travelTo(now()->startOfSecond());
    $this->actingAs($actor);

    Livewire::test(ListUsers::class)->assertTableActionHidden('resetTwoFactor', $actor)
        ->callTableAction('resetTwoFactor', $target, ['reason' => 'Lost phone', 'code' => otp($actorSecret)])
        ->assertHasNoTableActionErrors();

    $target->refresh();
    expect($target->getAppAuthenticationSecret())->toBeNull()
        ->and($target->two_factor_confirmed_at)->toBeNull()
        ->and($target->two_factor_was_protected)->toBeFalse()
        ->and($target->two_factor_grace_started_at->equalTo(now()))->toBeTrue()
        ->and($target->remember_token)->not->toBe($token)
        ->and($target->sessions_ended_at)->not->toBeNull();
    $entry = AdminAuditEntry::query()->where('action', AuditAction::TwoFactorReset->value)->sole();
    expect($entry->user_id)->toBe($actor->id)->and($entry->data['reason'])->toBe('Lost phone');
});

it('refuses a reset without the right, a code, a reason, for oneself or for a stronger account (TF-14)', function () {
    $service = app(StaffTwoFactor::class);
    $admin = securityAdmin();
    ['secret' => $secret] = giveSecondStep($admin);
    $weak = staffWith(['users.view', 'users.reset_two_factor']);
    ['secret' => $weakSecret] = giveSecondStep($weak);
    $manager = staffWith(['orders.view']);
    giveSecondStep($manager);

    expect(fn () => $service->resetByStaff(staffWith(['users.update']), $manager, 'r', '000000'))->toThrow(AuthorizationException::class)
        ->and(fn () => $service->resetByStaff($admin, $admin, 'r', otp($secret)))->toThrow(StaffAccessException::class)
        ->and(fn () => $service->resetByStaff($weak, $admin, 'r', otp($weakSecret)))->toThrow(StaffAccessException::class)
        ->and(fn () => $service->resetByStaff($admin, $manager, '  ', otp($secret)))->toThrow(StaffAccessException::class)
        ->and(fn () => $service->resetByStaff($admin, $manager, 'r', '000000'))->toThrow(StaffAccessException::class)
        ->and($manager->refresh()->getAppAuthenticationSecret())->not->toBeNull();
});

it('gives an unreadable secret no term, keeps the mark over a reset and warns in shop:doctor (TF-12)', function () {
    $user = securityAdmin();
    giveSecondStep($user);
    breakSecret($user);
    $this->actingAs($user);

    $this->get('/admin')->assertRedirect(MySecurity::getUrl());
    expect($user->refresh()->two_factor_was_protected)->toBeTrue()
        ->and($user->two_factor_grace_started_at)->toBeNull();

    $checks = collect(app(EnvironmentChecker::class)->run())->keyBy('key');
    expect($checks['two_factor']->value)->toContain('1')->and($checks['two_factor']->status->value)->toBe('warning');

    Artisan::call('shop:2fa-reset', ['email' => $user->email, '--force' => true]);
    $user->refresh();
    expect($user->two_factor_was_protected)->toBeTrue()
        ->and($user->two_factor_grace_started_at)->toBeNull()
        ->and($user->getAttributes()['app_authentication_secret'])->toBeNull()
        ->and(app(TwoFactorOverview::class)->get()['unreadable'])->toBe(1);

    // Only a successful setup takes the mark off.
    giveSecondStep($user);
    expect($user->two_factor_was_protected)->toBeFalse();
});

it('resets from the console with a confirmation, as the system (TF-14)', function () {
    $user = securityAdmin();
    giveSecondStep($user);
    $other = securityAdmin();
    giveSecondStep($other);

    $this->artisan('shop:2fa-reset', ['email' => 'nobody@example.test', '--force' => true])->assertExitCode(1);
    $this->artisan('shop:2fa-reset', ['email' => $user->email])->expectsConfirmation(__('security.console.confirm_one', ['email' => $user->email]), 'no')->assertExitCode(1);
    expect($user->refresh()->getAppAuthenticationSecret())->not->toBeNull();

    $this->artisan('shop:2fa-reset', ['--all' => true])->expectsQuestion(__('security.console.confirm_all'), 'НЕТ')->assertExitCode(1);
    $this->artisan('shop:2fa-reset', ['--all' => true])->expectsQuestion(__('security.console.confirm_all'), 'СБРОС')->assertExitCode(0);

    expect($user->refresh()->getAppAuthenticationSecret())->toBeNull()
        ->and($other->refresh()->getAppAuthenticationSecret())->toBeNull();
    $entry = AdminAuditEntry::query()->where('action', AuditAction::TwoFactorReset->value)->where('subject_id', $user->id)->sole();
    expect($entry->user_id)->toBeNull()
        ->and($entry->source->value)->toBe('system')
        ->and($entry->data)->toEqual(['via' => 'console', 'all' => true]);
});

/* TF-15 */

it('weakens the rules only with a code of the person saving (TF-15)', function () {
    $admin = securityAdmin();
    $writer = app(SecuritySettingsWriter::class);

    // Without a set up second step nothing can be weakened, even during the term.
    expect(fn () => $writer->save($admin, ['two_factor_enabled' => false]))->toThrow(StaffAccessException::class, __('security.errors.setup_first'));

    ['secret' => $secret] = giveSecondStep($admin);
    expect(fn () => $writer->save($admin, ['two_factor_enabled' => false]))->toThrow(StaffAccessException::class)
        ->and(fn () => $writer->save($admin, ['remember_days' => 5], '000000'))->toThrow(StaffAccessException::class)
        ->and(app(SecuritySettings::class)->two_factor_enabled)->toBeTrue();

    // Strengthening needs the right only.
    $writer->save($admin, ['two_factor_required_for' => 'everyone', 'two_factor_grace_days' => 3]);
    $writer->save($admin, ['remember_days' => 5], otp($secret));

    expect(app(SecuritySettings::class)->remember_days)->toBe(5)
        ->and(AdminAuditEntry::query()->where('action', AuditAction::SecuritySettingsChanged->value)->latest('id')->first()->data['changes']['remember_days'])->toBe([0, 5]);
});

it('refuses a direct Livewire save without a code and without the right (TF-15)', function () {
    $admin = securityAdmin();
    giveSecondStep($admin);
    $this->actingAs($admin);

    Livewire::test(ManageSecuritySettings::class)
        ->set('data.two_factor_enabled', false)->call('save')->assertHasErrors('data.confirmation_code');
    expect(app(SecuritySettings::class)->two_factor_enabled)->toBeTrue();

    $viewer = staffWith(['settings.security.view']);
    expect(fn () => app(SecuritySettingsWriter::class)->save($viewer, ['two_factor_grace_days' => 1]))->toThrow(AuthorizationException::class);
});

/* TF-16, TF-17 */

it('shows the state of each staff member in the list (TF-16)', function () {
    $admin = securityAdmin();
    giveSecondStep($admin);
    $waiting = securityAdmin();
    app(StaffTwoFactor::class)->gate($waiting);
    $manager = staffWith(['orders.view']);
    $this->actingAs($admin);

    Livewire::test(ListUsers::class)
        ->assertTableColumnStateSet('two_factor_state', __('security.users.configured'), $admin)
        ->assertTableColumnStateSet('two_factor_state', __('security.users.grace_until', ['date' => now()->addDays(7)->format('d.m')]), $waiting)
        ->assertTableColumnStateSet('two_factor_state', __('security.users.not_configured'), $manager)
        ->filterTable('two_factor_configured', false)
        ->assertCanSeeTableRecords([$waiting, $manager])->assertCanNotSeeTableRecords([$admin]);
});

it('tells a new administrator about the term (TF-17)', function () {
    $this->artisan('shop:create-admin', ['--name' => 'A', '--email' => 'new@example.test', '--password' => 'long-password-1'])
        ->expectsOutputToContain(__('security.console.admin_grace', ['days' => 7]))->assertExitCode(0);
});
