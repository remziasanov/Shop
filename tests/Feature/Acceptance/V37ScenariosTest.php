<?php

declare(strict_types=1);

use App\Enums\CookieBannerMode;
use App\Enums\CookieCategory;
use App\Enums\StaffSignInReason;
use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\MySecurity;
use App\Livewire\Storefront\CheckoutForm;
use App\Mail\StaffSecurityNoticeMail;
use App\Models\CookieConsent;
use App\Models\StaffSignIn;
use App\Models\User;
use App\Services\Analytics\TrafficSourceResolver;
use App\Services\Consent\ConsentState;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\System\Cleanup;
use App\Services\Users\SecuritySettingsWriter;
use App\Services\Users\StaffSessions;
use App\Services\Users\StaffSignInJournal;
use App\Services\Users\StaffTwoFactor;
use App\Settings\AppearanceSettings;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\A11yDom;

require_once __DIR__.'/../../Support/security.php';
require_once __DIR__.'/../../Support/a11y.php';
require_once __DIR__.'/../../Support/storefront_sales.php';
require_once __DIR__.'/../../Support/analytics.php';

/*
 * TZ 45.13, scenarios 52–54 of version 3.7. The steps a browser or a phone does (a real authenticator, the look on
 * 390 px, a screen reader) are the manual checklist in docs/PROGRESS.md.
 */

/** One attempt on the sign-in page; Filament's own 5 a minute are moved out of the way. */
function v37SignIn(string $email, string $password = 'password', ?string $device = null): Testable
{
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    app(RateLimiter::class)->clear('livewire-rate-limiter:'.sha1(Login::class.'|authenticate|'.request()->ip()));
    $livewire = $device === null ? Livewire::getFacadeRoot() : Livewire::withCookies([StaffSignInJournal::COOKIE => $device]);

    return $livewire->test(Login::class)->set('data.email', $email)->set('data.password', $password)->call('authenticate');
}

function v37SignOut(): void
{
    Auth::guard('web')->logout();
    cookie()->flushQueuedCookies();
}

it('scenario 52: code sign-in and journal, from off through the term and the lost phone to the reset', function (): void {
    Mail::fake();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $olga = securityAdmin(['email' => 'olga@example.test']);
    $ivan = securityAdmin(['email' => 'ivan@example.test']);
    $peter = User::factory()->manager()->create(['email' => 'peter@example.test']);

    // Nothing changed after the update: no second step, no journal line, no device cookie.
    v37SignIn($olga->email)->assertHasNoErrors();
    expect(Auth::guard('web')->id())->toBe($olga->id)->and(StaffSignIn::query()->count())->toBe(0)
        ->and(cookie()->queued(StaffSignInJournal::COOKIE))->toBeNull()->and(MySecurity::canAccess())->toBeFalse();
    v37SignOut();

    // Olga switches both on. Her admin pages warn her; the manager sees nothing.
    app(SecuritySettingsWriter::class)->save($olga, ['two_factor_enabled' => true, 'sign_in_journal_enabled' => true]);
    $this->actingAs($olga)->get('/admin')->assertOk()->assertSee('data-two-factor-grace', false)->assertSee('role="status"', false);
    $this->actingAs($peter)->get('/admin')->assertOk()->assertDontSee('data-two-factor-grace', false);
    v37SignOut();

    ['secret' => $secret, 'codes' => $codes] = giveSecondStep($olga);
    expect($olga->getRawOriginal('app_authentication_secret'))->not->toContain($secret);

    // A wrong code is refused and written down; a right one opens the session and cannot be used twice.
    $page = v37SignIn($olga->email)->set('data.multiFactor.app.code', '000000')->call('authenticate')->assertHasErrors('data.multiFactor.app.code');
    $code = otp($secret);
    $page->set('data.multiFactor.app.code', $code)->call('authenticate')->assertHasNoErrors();
    expect(StaffSignIn::query()->where('reason', StaffSignInReason::Code->value)->count())->toBe(1)
        ->and(Auth::guard('web')->id())->toBe($olga->id);
    v37SignOut();
    v37SignIn($olga->email)->set('data.multiFactor.app.code', $code)->call('authenticate')->assertHasErrors('data.multiFactor.app.code');

    // A recovery code works once.
    v37SignIn($olga->email)->set('data.multiFactor.app.useRecoveryCode', true)->set('data.multiFactor.app.recoveryCode', $codes[0])
        ->call('authenticate')->assertHasNoErrors();
    expect($olga->refresh()->getAppAuthenticationRecoveryCodes())->toHaveCount(7);
    v37SignOut();

    // Ivan never sets the code up: after the term only the setup page is left, files included.
    $twoFactor = app(StaffTwoFactor::class);
    $this->actingAs($ivan)->get('/admin')->assertOk();
    $this->travel(8)->days();
    $this->actingAs($ivan->refresh())->get('/admin')->assertRedirect(MySecurity::getUrl());
    expect($this->actingAs($ivan)->get(route('admin.help.cron'))->getStatusCode())->toBeIn([302, 403]);
    expect($twoFactor->allowsTelegram($ivan))->toBeFalse();
    v37SignOut();

    // Ivan loses the phone and the codes: Olga resets him with her own code, he gets a new term.
    ['secret' => $ivanSecret] = giveSecondStep($ivan);
    $twoFactor->resetByStaff($olga->refresh(), $ivan->refresh(), 'Потерял телефон', $codes[1]);
    expect($ivan->refresh()->getAppAuthenticationSecret())->toBeNull()->and($twoFactor->graceDaysLeft($ivan))->toBe(7)
        ->and(fn () => $twoFactor->resetByStaff($peter, $ivan, 'x', '000000'))->toThrow(AuthorizationException::class);

    // The server command is the last way back; an unreadable secret keeps the mark and gets no term.
    $this->artisan('shop:2fa-reset', ['email' => $olga->email, '--force' => true])->assertExitCode(0);
    giveSecondStep($olga);
    breakSecret($olga);
    $this->travel(1)->minutes();
    $this->flushSession();
    v37SignIn($olga->email)->assertHasNoErrors();
    $this->get('/admin')->assertRedirect(MySecurity::getUrl());
    $term = $olga->refresh()->two_factor_grace_started_at;
    $this->artisan('shop:2fa-reset', ['email' => $olga->email, '--force' => true])->assertExitCode(0);
    expect($olga->refresh()->two_factor_was_protected)->toBeTrue()->and($olga->two_factor_grace_started_at)->toEqual($term);
    v37SignOut();

    // Ten wrong passwords close Peter's account for others, not for the browser he used; a ghost login reads the same.
    securitySettings(['two_factor_enabled' => false, 'lockout_enabled' => true, 'lockout_by_network' => false, 'new_device_notice' => true]);
    v37SignIn($peter->email)->assertHasNoErrors();
    $device = cookie()->queued(StaffSignInJournal::COOKIE)->getValue();
    v37SignOut();

    foreach (range(1, 10) as $i) {
        v37SignIn($peter->email, 'wrong-password');
    }

    $locked = __('security.errors.locked', ['minutes' => 15]);
    expect(v37SignIn($peter->email)->errors()->first('data.email'))->toBe($locked);
    v37SignIn($peter->email, device: $device)->assertHasNoErrors();
    v37SignOut();
    $this->travel(16)->minutes();
    v37SignIn($peter->email)->assertHasNoErrors();
    v37SignOut();

    // A new browser of Olga is announced, without links.
    v37SignIn($olga->email, device: str_repeat('a', 64))->assertHasNoErrors();
    Mail::assertSent(StaffSecurityNoticeMail::class, fn ($mail): bool => $mail->hasTo($olga->email) && ! str_contains($mail->plainText(), 'http'));

    // «Завершить все сеансы» leaves the other browser outside.
    app(StaffSessions::class)->end($olga->fresh());
    Auth::forgetGuards();
    $this->get('/admin')->assertRedirect(route('filament.admin.auth.login'));

    // Switching off asks nobody and keeps what was set up; the journal is cleaned after its term.
    ['secret' => $kept] = giveSecondStep($ivan);
    securitySettings(['two_factor_enabled' => false, 'sign_in_journal_enabled' => false]);
    expect($ivan->refresh()->getAppAuthenticationSecret())->toBe($kept)->and($ivanSecret)->not->toBe($kept);
    securitySettings(['two_factor_enabled' => true]);
    expect(app(StaffTwoFactor::class)->isConfigured($ivan))->toBeTrue();
    $lines = StaffSignIn::query()->count();
    $this->travel(91)->days();
    app(Cleanup::class)->run(microtime(true) + 30);
    expect($lines)->toBeGreaterThan(0)->and(StaffSignIn::query()->count())->toBe(0);
});

it('scenario 53: the simple banner as before, the choice, the refusal, the withdrawal and the way back', function (): void {
    Cache::flush();
    legalSettings(['cookie_banner_enabled' => true]);
    metrika(['metrika_enabled' => true, 'metrika_counter_id' => '12345678']);
    seoSettings(['head_code' => '<script>window.pixel=1</script>', 'head_code_category' => CookieCategory::Marketing]);

    $visit = function (?string $cookie, string $url = '/?utm_source=vk') {
        $this->unencryptedCookies = [];
        $this->defaultCookies = [];
        $this->flushSession();

        if ($cookie !== null) {
            $this->withUnencryptedCookie(ConsentState::COOKIE, $cookie);
        }

        return $this->get($url)->assertOk();
    };
    $source = fn ($response): bool => collect($response->headers->getCookies())->contains(fn ($c) => $c->getName() === TrafficSourceResolver::COOKIE);

    // As before the stage: one button, no settings page.
    $visit(null)->assertSee('data-cookie-banner', false)->assertDontSee('data-cookie-choice', false);
    $this->get('/cookie-settings')->assertNotFound();

    legalSettings(['cookie_mode' => CookieBannerMode::Choice]);
    $new = $visit(null);
    $new->assertSee('data-cookie-choice', false)->assertDontSee('12345678', false)->assertDontSee('window.pixel', false);
    expect($source($new))->toBeFalse()->and((string) $new->getContent())->toContain('name="analytics" value="1"')->toContain('name="marketing" value="1"')
        ->not->toMatch('/name="(analytics|marketing)" value="1"\s+checked/');

    // «Только необходимые».
    $this->post('/cookie-consent', ['choice' => 'necessary'])->assertRedirect()->assertPlainCookie(ConsentState::COOKIE, '2.0.0');
    $visit('2.0.0')->assertDontSee('data-cookie-banner', false)->assertDontSee('12345678', false)->assertDontSee('window.pixel', false);

    // Analytics only: the reply carries the counter, the next page has it, without the pixel.
    $reply = $this->postJson('/cookie-consent', ['choice' => 'save', 'analytics' => '1'])->assertOk();
    expect(json_encode($reply->json()))->toContain('12345678');
    $visit('2.1.0')->assertSee('12345678', false)->assertDontSee('window.pixel', false);
    $visit('2.1.1')->assertSee('window.pixel', false);

    // An old «1» is no choice.
    $visit('1')->assertSee('data-cookie-choice', false)->assertDontSee('12345678', false);

    // The settings page has no banner and takes analytics back.
    $visit('2.1.0', '/cookie-settings')->assertDontSee('data-cookie-banner', false);
    $this->withUnencryptedCookies([ConsentState::COOKIE => '2.1.0', '_ym_uid' => 'a'])->withCookie(TrafficSourceResolver::COOKIE, 'x')
        ->post('/cookie-consent/page', ['choice' => 'save'])->assertRedirect()
        ->assertCookieExpired(TrafficSourceResolver::COOKIE)->assertCookieExpired('_ym_uid');

    // A foreign return address is refused, the 21st request a minute is limited.
    $this->withHeader('referer', 'https://evil.test/x')->post('/cookie-consent', ['choice' => 'all'])->assertRedirect(route('home'));
    $last = null;

    foreach (range(1, 25) as $i) {
        $last = $this->post('/cookie-consent', ['choice' => 'all']);
    }

    $last->assertStatus(429);
    $this->travel(2)->minutes();

    // The journal: a line per change, anonymized with the customer.
    expect(CookieConsent::query()->count())->toBe(0);
    legalSettings(['cookie_journal_enabled' => true, 'cookie_journal_seen' => true]);
    $customer = makeCustomer();
    $this->unencryptedCookies = [];
    $this->defaultCookies = [];
    $this->flushSession();
    signInCustomer($this, $customer);
    $this->post('/cookie-consent', ['choice' => 'all']);
    $this->withUnencryptedCookie(ConsentState::COOKIE, '2.1.1')->post('/cookie-consent', ['choice' => 'all']);
    expect(CookieConsent::query()->count())->toBe(1)->and(CookieConsent::query()->sole()->customer_id)->toBe($customer->id)
        ->and(CookieConsent::query()->sole()->ip)->toBe('127.0.0.0');
    app(CustomerAnonymizer::class)->anonymize($customer->fresh());
    expect(CookieConsent::query()->sole()->customer_id)->toBeNull()->and(CookieConsent::query()->sole()->ip)->toBeNull();

    // Back to the simple banner: a refusal stays a refusal, a new visitor gets the old banner.
    legalSettings(['cookie_mode' => CookieBannerMode::Simple]);
    $this->app['auth']->forgetGuards();
    $visit('2.0.0')->assertDontSee('data-cookie-banner', false)->assertDontSee('12345678', false);
    $visit('2.1.0')->assertSee('12345678', false)->assertDontSee('window.pixel', false);
    $visit(null)->assertSee('data-cookie-banner', false)->assertSee('cookie_consent=1', false);
});

it('scenario 54: nothing visible changes, the markup passes the linters, the four settings work one by one', function (): void {
    // The theme and font files are those of the stage before (D-382).
    expect(hash_file('sha256', base_path('docs/themes/themes.json')))->toBe('33f190b7ca6725a2824536d377be064939e529662664f995d6a11c13bbe3a343')
        ->and(hash_file('sha256', base_path('docs/themes/fonts.json')))->toBe('b26b167e8be160e2ef65f5c29fde5d86f3aad27f0fbed8aacc35774ef94eae31');

    $shop = a11yShop();

    foreach (['/', '/product/futbolka', '/cart', '/checkout'] as $url) {
        expect(A11yDom::lint((string) $this->withCookie('cart', $shop['cart']->token)->get($url)->assertOk()->getContent()))->toBe([]);
    }

    // The sizes are a named radio group; «В корзину» is announced by the toast, which never takes the focus.
    $this->get('/product/futbolka')->assertSee('role="radiogroup"', false)->assertSee('role="status" aria-live="polite" class="pointer-events-auto"', false)
        // The reservation window is a named dialog that makes the page behind it inert.
        ->assertSee('role="dialog" aria-modal="true"', false)->assertSee('x-trap.noscroll.inert="open"', false);

    // Checkout with an empty phone: the summary, an invalid field with its message, autocomplete and «обязательное поле».
    $checkout = fillCheckout(livewireWithCart(CheckoutForm::class, $shop['cart']), overrides: ['phone' => ''])->call('submit')->assertHasErrors('phone');
    $html = $checkout->html();
    expect($html)->toContain('aria-invalid="true"')->toContain('id="co-phone-error"')->toContain('aria-describedby="co-phone-error"')
        ->toContain('autocomplete="tel"')->toContain(__('a11y.required'))->toContain('role="alert"')
        ->and(A11yDom::lint($html, page: false))->toBe([]);

    // The settings, one by one; off again brings the same CSS back.
    $appearance = app(AppearanceSettings::class);
    $appearance->theme_id = 'pudra';
    $appearance->save();
    Cache::flush();
    $css = function (): string {
        preg_match('~<style>(.*?)</style>~s', (string) $this->get('/')->getContent(), $match);

        return $match[1];
    };
    $off = $css->call($this);

    foreach (['a11y_high_contrast', 'a11y_underline_links', 'a11y_strong_focus'] as $name) {
        $appearance->{$name} = true;
        $appearance->save();
        expect($css->call($this))->not->toBe($off);
        $appearance->{$name} = false;
        $appearance->save();
        expect($css->call($this))->toBe($off);
    }

    $appearance->a11y_slider_pause = true;
    $appearance->save();
    $this->get('/')->assertSee('data-slider-pause', false);

    // The banner with categories and the settings page pass the linter as well.
    legalSettings(['cookie_mode' => CookieBannerMode::Choice, 'cookie_banner_enabled' => true]);

    foreach (['/', '/cookie-settings'] as $url) {
        expect(A11yDom::lint((string) $this->get($url)->assertOk()->getContent()))->toBe([]);
    }
});
