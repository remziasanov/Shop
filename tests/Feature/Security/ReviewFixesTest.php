<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/security.php';
require_once __DIR__.'/../../Support/telegram_miniapp.php';
require_once __DIR__.'/../../Support/telegram_staff.php';
require_once __DIR__.'/../../Support/blog.php';
require_once __DIR__.'/../../Support/admin_outline.php';

use App\Enums\AuditAction;
use App\Enums\StaffTwoFactorScope;
use App\Exceptions\StaffAccessException;
use App\Filament\Pages\Auth\Login;
use App\Filament\Resources\StaffSignIns\Pages\ListStaffSignIns;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Http\Middleware\EnsureStaffSecurity;
use App\Models\AdminAuditEntry;
use App\Models\BlogPost;
use App\Models\CustomerGroup;
use App\Models\Order;
use App\Models\StaffSignIn;
use App\Models\User;
use App\Services\Access\ViewerContext;
use App\Services\Telegram\Staff\StaffOrderNotifier;
use App\Services\Themes\ThemePreview;
use App\Services\Users\StaffLoginLockout;
use App\Services\Users\StaffSignInJournal;
use App\Services\Users\StaffTwoFactor;
use Filament\Auth\Pages\PasswordReset\ResetPassword;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Livewire\Livewire;

beforeEach(function (): void {
    Mail::fake();
});

/** A password posted to the login page, Filament's own limit moved out of the way. */
function postPassword(string $email, string $password = 'password', bool $remember = false)
{
    app(RateLimiter::class)->clear('livewire-rate-limiter:'.sha1(Login::class.'|authenticate|'.request()->ip()));

    return Livewire::test(Login::class)->set('data.email', $email)->set('data.password', $password)->set('data.remember', $remember)->call('authenticate');
}

/** Past the setup term, without a second step. */
function overdueStaff(User $user): User
{
    securitySettings(['two_factor_grace_days' => 0]);

    return $user;
}

it('lifts the lock from the line of the journal (LJ-10)', function () {
    securitySettings(['lockout_enabled' => true, 'lockout_attempts' => 5, 'lockout_by_network' => false, 'sign_in_journal_enabled' => true, 'sign_in_journal_seen' => true]);
    $target = staffWith(['orders.view']);

    foreach (range(1, 6) as $i) {
        postPassword($target->email, 'wrong-password');
    }

    $line = StaffSignIn::query()->where('result', 'locked')->sole();
    expect($line->user_id)->toBe($target->id);

    $this->actingAs(securityAdmin());
    Livewire::test(ListStaffSignIns::class)->callTableAction('unlock', $line)->assertHasNoTableActionErrors();

    expect(app(StaffLoginLockout::class)->isLocked($target))->toBeFalse();
});

it('writes no sign-in for a refused opening of «Рабочее место» (TF-13)', function () {
    $this->withoutVite();
    staffBot();
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
    securitySettings(['two_factor_enabled' => true, 'sign_in_journal_enabled' => true]);
    [$user] = linkedStaff(['orders.view', 'users.view']);
    overdueStaff($user);

    $url = $this->postJson('/tg/session', ['initData' => tgInitData(['start_param' => 'staff'], ['id' => 555, 'first_name' => 'Ivan'])])->assertOk()->json('url');

    expect(Auth::guard('telegram_staff')->check())->toBeFalse()
        ->and(StaffSignIn::query()->count())->toBe(0);
    $this->get($url)->assertForbidden()->assertSee(__('security.telegram.setup_required'));
});

it('sends no personal message with customer data to a staff member limited to setup (TF-13)', function () {
    staffBot();
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
    securitySettings(['two_factor_enabled' => true, 'two_factor_required_for' => StaffTwoFactorScope::Everyone]);
    [$user] = linkedStaff();
    $user->forceFill(['telegram_personal_notify' => true])->save();
    $order = Order::factory()->create();
    $notifier = app(StaffOrderNotifier::class);

    securitySettings(['two_factor_grace_days' => 0]);
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 2]])]);
    expect($notifier->sendPersonal($order, $user->refresh()))->toBeFalse();

    giveSecondStep($user);
    expect($notifier->sendPersonal($order, $user->refresh()))->toBeTrue();
});

it('keeps the recovery code of the actor when there is nothing to reset (TF-14)', function () {
    securitySettings(['two_factor_enabled' => true]);
    $actor = securityAdmin();
    ['codes' => $codes] = giveSecondStep($actor);
    $target = staffWith(['orders.view']);

    expect(fn () => app(StaffTwoFactor::class)->resetByStaff($actor, $target, 'r', $codes[0]))
        ->toThrow(StaffAccessException::class, __('security.errors.nothing_to_reset'))
        ->and($actor->refresh()->getAppAuthenticationRecoveryCodes())->toHaveCount(8);
});

it('shows the refusal in the window of «Завершить все сеансы» (LJ-13)', function () {
    securitySettings(['sign_in_journal_enabled' => true, 'sign_in_journal_seen' => true]);
    $target = staffWith(['orders.view']);
    $this->actingAs(securityAdmin());

    Livewire::test(ListUsers::class)
        ->callTableAction('endSessions', $target, ['reason' => '   '])
        ->assertHasTableActionErrors(['reason']);
});

it('stops a copied «remember me» cookie after the days allowed (TF-11)', function () {
    securitySettings(['two_factor_enabled' => true, 'remember_days' => 3]);
    $user = securityAdmin();
    postPassword($user->email, remember: true);
    $guard = Auth::guard('web');
    $name = $guard->getRecallerName();
    $cookie = cookie()->queued($name)->getValue();
    $restore = function () use ($name, $cookie) {
        session()->flush();
        Auth::forgetGuards();

        return $this->withCookie($name, $cookie)->get('/admin');
    };

    $this->travel(2)->days();
    $restore()->assertOk();

    $this->travel(2)->days();
    $restore()->assertRedirect(route('filament.admin.auth.login'));

    // A password sign-in replaces the expired token; the copied cookie stays dead.
    session()->flush();
    Auth::forgetGuards();
    cookie()->flushQueuedCookies();
    postPassword($user->email, remember: true);
    expect(cookie()->queued($name)->getValue())->not->toBe($cookie);
    $restore()->assertRedirect(route('filament.admin.auth.login'));
});

it('asks for the code at the first sign-in after a password reset (TF-05)', function () {
    securitySettings(['two_factor_enabled' => true]);
    $user = securityAdmin();
    giveSecondStep($user);
    $token = Password::broker('users')->createToken($user);

    Livewire::test(ResetPassword::class, ['email' => $user->email, 'token' => $token])
        ->set('password', 'another-password-1')->set('passwordConfirmation', 'another-password-1')->call('resetPassword');
    $page = postPassword($user->email, 'another-password-1')->assertHasNoErrors();

    expect(Auth::guard('web')->check())->toBeFalse()
        ->and($page->get('userUndertakingMultiFactorAuthentication'))->not->toBeNull()
        ->and($user->refresh()->sessions_ended_at)->not->toBeNull()
        ->and(AdminAuditEntry::query()->where('action', AuditAction::TwoFactorDisabled->value)->count())->toBe(0);
});

it('shows a staff member limited to setup the public storefront (TF-08, BL-10, CG-18, TH-27)', function () {
    enableBlog();
    securitySettings(['two_factor_enabled' => true]);
    $admin = securityAdmin();
    $draft = BlogPost::factory()->create(['slug' => 'draft-post']);
    $this->actingAs($admin);
    $themes = app(ThemePreview::class);
    session()->put(ViewerContext::PREVIEW_KEY, CustomerGroup::retail()->id);

    $this->get('/blog/draft-post')->assertOk();
    expect($themes->canPreview($admin))->toBeTrue();

    overdueStaff($admin);
    $admin->forceFill(['two_factor_grace_started_at' => now()->subDay()])->save();
    Auth::guard('web')->setUser($admin->refresh());

    $this->get('/blog/draft-post')->assertNotFound();
    expect($themes->canPreview($admin))->toBeFalse()
        ->and(app(ViewerContext::class)->isPreview())->toBeFalse();
});

it('adds no query to an admin request, switched off and on (NF-166)', function (bool $on) {
    securitySettings(['two_factor_enabled' => $on]);
    $user = securityAdmin();

    if ($on) {
        giveSecondStep($user);
    }

    $this->actingAs($user);
    $count = function (bool $withMiddleware): int {
        Auth::guard('web')->setUser(User::query()->findOrFail(Auth::guard('web')->id()));
        $withMiddleware ? null : $this->withoutMiddleware(EnsureStaffSecurity::class);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get('/admin/users')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $count(true);
    $with = $count(true);
    $without = $count(false);

    expect($with)->toBe($without);
})->with([false, true]);

it('renders the login page and admin pages as on main while everything is off (NF-163)', function () {
    $baseline = fn (string $name): string => (string) file_get_contents(base_path('tests/Fixtures/stage35-baseline/'.$name.'.txt'));
    $outlines = adminOutlines($this);

    foreach (['login', 'users', 'user-edit', 'roles'] as $name) {
        expect($outlines[$name])->toBe($baseline($name), $name);
    }

    // The known differences: the settings pages the functions of stages 35 and 36 are switched on at, and the two
    // stage 37 pages of the admin hints, on after the update by the owner's decision D-429. The loading text stage 37
    // translated (NF-189, «Загрузка…») and the «Как это работает» blocks of the lists (HN-12) are written into the
    // fixtures; «Справка» of phase 2 (D-433) is a known difference of the menu.
    $menu = explode("\n", $outlines['menu']);
    $added = array_values(array_diff($menu, explode("\n", $baseline('menu'))));

    expect($added)->toBe(['a href=/admin/features', 'a href=/admin/manage-security-settings', 'a href=/admin/manage-b2b-settings', 'a href=/admin/manage-integration-settings', 'a href=/admin/manage-help-settings', 'a href=/admin/help'])
        ->and(implode("\n", array_values(array_diff($menu, $added))))->toBe($baseline('menu'));
});

it('records a refused «remember me» restore as a failure, not a sign-in, and tells nobody of a new device (TF-11, LJ-09)', function (int $days) {
    securitySettings(['two_factor_enabled' => true, 'remember_days' => 3, 'sign_in_journal_enabled' => true, 'new_device_notice' => true]);
    $user = securityAdmin();
    postPassword($user->email, remember: true);
    $name = Auth::guard('web')->getRecallerName();
    $cookie = cookie()->queued($name)->getValue();
    cookie()->flushQueuedCookies();
    session()->flush();
    Auth::forgetGuards();

    securitySettings(['remember_days' => $days]);
    $this->travel(4)->days();
    $this->withCookie($name, $cookie)->get('/admin')->assertRedirect(route('filament.admin.auth.login'));

    expect(StaffSignIn::query()->where('result', 'success')->count())->toBe(1)
        ->and(StaffSignIn::query()->where('result', 'failed')->sole()->reason->value)->toBe('remember_refused')
        ->and(cookie()->queued(StaffSignInJournal::COOKIE))->toBeNull();
    Mail::assertNothingSent();
})->with([3, 0]);
