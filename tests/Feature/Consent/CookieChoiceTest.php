<?php

declare(strict_types=1);

use App\Enums\CookieBannerMode;
use App\Enums\CookieCategory;
use App\Models\Page;
use App\Models\TelegramAccount;
use App\Services\Analytics\TrafficSourceResolver;
use App\Services\Consent\ConsentState;
use App\Services\Consent\CookieChoice;
use App\Services\Consent\CookieRegistry;
use App\Services\Content\DefaultPageTemplates;
use App\Settings\LegalSettings;
use App\Settings\SeoSettings;
use App\Support\TelegramMode;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * Cookie choice (TZ 45.6…45.7, CK-01…CK-13).
 */
beforeEach(function (): void {
    metrika();
    setSettings(SeoSettings::class, [
        'head_code' => '<script>window.headCode=1</script>',
        'body_code' => '<script>window.bodyCode=1</script>',
        'head_code_category' => CookieCategory::Analytics,
        'body_code_category' => CookieCategory::Marketing,
        'verification_meta' => '<meta name="v" content="1">',
    ]);
});

function cookieChoiceMode(array $values = []): void
{
    legalSettings(['cookie_mode' => CookieBannerMode::Choice, 'cookie_banner_enabled' => true, ...$values]);
}

/** The cookies of the previous request of a test are not the next visitor's. */
function forgetCookies(object $test): void
{
    (function (): void {
        $this->unencryptedCookies = [];
        $this->defaultCookies = [];
    })->call($test);
}

/** A page with a source in the address, so the source cookie can be set. */
function consentVisit(?string $cookie, string $url = '/?utm_source=ads'): TestResponse
{
    $test = test()->target;
    forgetCookies($test);
    $test->flushSession();

    if ($cookie !== null) {
        $test->withUnencryptedCookie(ConsentState::COOKIE, $cookie);
    }

    return $test->get($url)->assertOk();
}

/** What a page holds for a visitor. */
function consentTraces(TestResponse $response): array
{
    $html = (string) $response->getContent();

    return [
        'counter' => str_contains($html, 'data-metrika') || str_contains($html, '12345678') || str_contains($html, 'mc.yandex'),
        'head' => str_contains($html, 'window.headCode'),
        'body' => str_contains($html, 'window.bodyCode'),
        'source' => collect($response->headers->getCookies())->contains(fn ($c) => $c->getName() === TrafficSourceResolver::COOKIE),
        'banner' => str_contains($html, 'data-cookie-banner'),
    ];
}

function consentExpected(bool $analytics, bool $marketing, bool $banner): array
{
    return ['counter' => $analytics, 'head' => $analytics, 'body' => $marketing, 'source' => $analytics, 'banner' => $banner];
}

it('keeps the simple mode as it was: no category of its own, the old banner and value (CK-01)', function (): void {
    expect(app(LegalSettings::class)->cookie_mode)->toBe(CookieBannerMode::Simple);

    $before = consentVisit(null);
    $before->assertSee('cookie_consent=1; Max-Age=31536000', false)->assertSee('data-pending', false)->assertDontSee('data-cookie-choice', false)
        ->assertDontSee(route('cookie-settings', [], false), false);
    // The pasted code of a visitor who has not answered is printed, as before.
    expect(consentTraces($before))->toMatchArray(['head' => true, 'body' => true, 'source' => false, 'banner' => true]);

    expect(consentTraces(consentVisit('1')))->toBe(consentExpected(true, true, false));
    $this->post('/cookie-consent', ['choice' => 'all'])->assertNotFound();
    $this->get('/cookie-settings')->assertNotFound();
});

it('has three categories, only the necessary one cannot be refused (CK-02)', function (): void {
    expect(array_column(CookieCategory::cases(), 'value'))->toBe(['necessary', 'analytics', 'marketing']);
    cookieChoiceMode(['cookie_analytics_text' => 'Текст аналитики']);

    $this->get('/')->assertSee('Необходимые')->assertSee('Аналитика')->assertSee('Реклама')->assertSee('Текст аналитики')
        ->assertSee('checked disabled', false)->assertDontSee('value="1" checked', false);
});

it('stores the choice as 2.a.m and treats anything else as no choice (CK-03)', function (): void {
    expect((new CookieChoice(true, false))->value())->toBe('2.1.0')->and(CookieChoice::parse('2.0.1')?->marketing)->toBeTrue();

    foreach (['1', '2', '2.1', '2.1.0.1', '2.2.0', '3.1.1', ' 2.1.1', "2.1.1\n", 'junk'] as $value) {
        expect(CookieChoice::parse($value))->toBeNull();
    }

    cookieChoiceMode(['cookie_choice_days' => 100]);
    $response = $this->post('/cookie-consent', ['choice' => 'save', 'analytics' => '1']);
    $cookie = collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === ConsentState::COOKIE);

    expect($cookie->getValue())->toBe('2.1.0')->and($cookie->isHttpOnly())->toBeFalse()
        ->and($cookie->getExpiresTime())->toBeGreaterThan(now()->addDays(99)->getTimestamp())->toBeLessThanOrEqual(now()->addDays(100)->getTimestamp() + 5);
});

it('decides in one place: nothing else reads the consent cookie (CK-04)', function (): void {
    $offenders = [];

    foreach ([app_path(), resource_path('views')] as $root) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
            if (! $file->isFile() || $file->getFilename() === 'ConsentState.php') {
                continue;
            }

            $source = (string) file_get_contents($file->getPathname());

            if (preg_match('/\'cookie_consent\'|"cookie_consent"|cookies?(->(get|has|cookie))?\(\s*ConsentState::COOKIE/', $source) === 1) {
                $offenders[] = $file->getPathname();
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('shows three equal buttons, a link for no-JavaScript and nothing pre-ticked (CK-05)', function (): void {
    $page = Page::factory()->create(['slug' => 'privacy-c']);
    cookieChoiceMode(['privacy_page_id' => $page->id]);

    $html = $this->get('/')->assertOk()->assertSee('data-cookie-choice', false)->assertSee('role="region"', false)
        ->assertSee('data-counter-page="normal"', false)->getContent();

    preg_match_all('/<(?:button|a)[^>]*class="([^"]*)"[^>]*>(Принять все|Только необходимые|Настроить)</u', $html, $matches);
    expect($matches[2])->toBe(['Принять все', 'Только необходимые', 'Настроить'])->and(array_unique($matches[1]))->toHaveCount(1)
        ->and($html)->toContain('href="'.route('cookie-settings', [], false).'"')->toContain('href="'.route('page.show', 'privacy-c', false).'"')
        ->not->toContain('12345678')->not->toContain('mc.yandex');
});

it('saves a choice by form and by script, the counter only in the reply with analytics (CK-06)', function (): void {
    cookieChoiceMode();

    $this->from(url('/catalog'))->post('/cookie-consent', ['choice' => 'all'])
        ->assertRedirect(url('/catalog'))->assertPlainCookie(ConsentState::COOKIE, '2.1.1');
    // Only the two flags and the button count.
    $this->postJson('/cookie-consent', ['choice' => 'necessary', 'analytics' => '1', 'extra' => 'x'])
        ->assertOk()->assertExactJson(['analytics' => false, 'marketing' => false, 'metrika' => null])->assertPlainCookie(ConsentState::COOKIE, '2.0.0');

    $reply = $this->postJson('/cookie-consent', ['choice' => 'save', 'analytics' => '1'])->assertOk()->json();
    expect($reply['metrika']['id'])->toBe(12345678)->and($reply['metrika']['params']['clickmap'])->toBeTrue()
        ->and($reply['metrika']['privateParams']['clickmap'])->toBeFalse();

    metrika(['metrika_enabled' => false]);
    expect($this->postJson('/cookie-consent', ['choice' => 'all'])->json('metrika'))->toBeNull();

    $this->postJson('/cookie-consent', ['choice' => 'everything'])->assertStatus(422);
});

it('returns only to an address of this site and limits the requests (CK-06, NF-167)', function (): void {
    cookieChoiceMode();

    foreach (['https://evil.example/x', '//evil.example/x', 'javascript:alert(1)'] as $referer) {
        $this->withHeader('referer', $referer)->post('/cookie-consent', ['choice' => 'all'])->assertRedirect(route('home'));
    }

    for ($i = 0; $i < 17; $i++) {
        $this->post('/cookie-consent', ['choice' => 'all']);
    }

    $this->post('/cookie-consent', ['choice' => 'all'])->assertStatus(429);
});

it('is protected by CSRF (NF-167)', function (): void {
    cookieChoiceMode();
    $middleware = app(PreventRequestForgery::class);
    $route = app('router')->getRoutes()->getByName('cookie-consent');

    expect($route->gatherMiddleware())->toContain('web')->and($route->excludedMiddleware())->toBe([])
        ->and($middleware->getExcludedPaths())->not->toContain('cookie-consent');
});

it('has a settings page with the choice, the cookies and the withdrawal, without the banner (CK-07)', function (): void {
    $this->get('/cookie-settings')->assertNotFound();
    cookieChoiceMode();

    $html = $this->get('/cookie-settings')->assertOk()
        ->assertSee('noindex', false)->assertSee('Выбор ещё не сделан')
        ->assertSee('shop_src')->assertSee('shop_staff_device')->assertDontSee('data-cookie-banner', false)->getContent();
    expect($this->get('/cookie-settings')->headers->get('Cache-Control'))->toContain('no-store');
    $this->get('/')->assertSee('data-cookie-settings-link', false);

    $until = (string) now()->addDays(10)->getTimestamp();
    $this->withUnencryptedCookie(ConsentState::COOKIE, '2.1.1')->withCookie(ConsentState::UNTIL_COOKIE, $until)->get('/cookie-settings')
        ->assertSee('аналитика — включена')->assertSee(now()->addDays(10)->format('d.m.Y'))->assertSee('value="1" checked', false);

    // Withdrawal: the form with everything unticked.
    $this->withUnencryptedCookie(ConsentState::COOKIE, '2.1.1')->post('/cookie-consent/page', ['choice' => 'save'])
        ->assertRedirect(route('cookie-settings'))->assertPlainCookie(ConsentState::COOKIE, '2.0.0');
    expect($html)->toContain(route('cookie-consent.page', [], false));
});

it('prints neither counter nor pasted code before the consent, per category (CK-08, CK-09)', function (): void {
    cookieChoiceMode();

    foreach ([null, 'junk', '1'] as $cookie) {
        expect(consentTraces(consentVisit($cookie)))->toBe(consentExpected(false, false, true), var_export($cookie, true));
    }

    expect(consentTraces(consentVisit('2.0.0')))->toBe(consentExpected(false, false, false))
        ->and(consentTraces(consentVisit('2.1.0')))->toBe(consentExpected(true, false, false))
        ->and(consentTraces(consentVisit('2.0.1')))->toBe(consentExpected(false, true, false))
        ->and(consentTraces(consentVisit('2.1.1')))->toBe(consentExpected(true, true, false));
    consentVisit(null)->assertSee('<meta name="v" content="1">', false)->assertDontSee('data-pending', false);

    // The counter waits for the consent whatever the old setting says.
    metrika(['metrika_require_consent' => false]);
    expect(consentTraces(consentVisit(null))['counter'])->toBeFalse();
});

it('prints a code of the necessary category to everyone (CK-09)', function (): void {
    cookieChoiceMode();
    setSettings(SeoSettings::class, ['body_code_category' => CookieCategory::Necessary]);

    expect(consentTraces(consentVisit('2.0.0'))['body'])->toBeTrue();
});

it('removes the source and the counter cookies on refusal, per category (CK-10)', function (): void {
    cookieChoiceMode(['cookie_cleanup_names' => ['_ym_uid', 'ad_id:marketing', 'bad name']]);
    $expired = function (array $data): array {
        $test = test()->target;
        forgetCookies($test);
        $response = $test->withUnencryptedCookies(['_ym_uid' => 'a', 'ad_id' => 'b', 'other' => 'c'])->withCookie('shop_src', 'x')
            ->post('http://shop.example.ru/cookie-consent', $data);

        return collect($response->headers->getCookies())->filter(fn ($c) => $c->getExpiresTime() <= 1)
            ->map(fn ($c) => $c->getName().'@'.($c->getDomain() ?? '-'))->sort()->values()->all();
    };
    config(['app.url' => 'http://shop.example.ru']);

    expect($expired(['choice' => 'save', 'marketing' => '1']))->toBe([
        '_ym_uid@-', '_ym_uid@example.ru', '_ym_uid@shop.example.ru', 'shop_src@-', 'shop_src@example.ru', 'shop_src@shop.example.ru',
    ])->and($expired(['choice' => 'save', 'analytics' => '1']))->toBe(['ad_id@-', 'ad_id@example.ru', 'ad_id@shop.example.ru'])
        ->and($expired(['choice' => 'all']))->toBe([]);
});

it('lists every cookie the code sets (CK-11)', function (): void {
    $names = array_column(app(CookieRegistry::class)->entries(), 'name');
    $found = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path())) as $file) {
        if (! $file->isFile()) {
            continue;
        }

        $source = (string) file_get_contents($file->getPathname());
        // Every call that creates a cookie: the factory, the framework helpers and the local wrappers.
        preg_match_all('/(?:StorefrontCookie::(?:make|build)|Cookie::make|\$this->cookie|(?<![>:\w])cookie)\(\s*([^,()]+?)\s*,/', $source, $matches);

        foreach ($matches[1] as $argument) {
            if (str_starts_with($argument, '$') || str_contains($argument, ' ')) {
                continue;
            }

            preg_match('/^namespace (.+);/m', $source, $namespace);
            [$class, $constant] = array_pad(explode('::', $argument), 2, null);
            expect($constant)->not->toBeNull($file->getPathname().': a cookie name must be a constant, got '.$argument);

            if ($class === 'self' || $class === 'static') {
                $class = $namespace[1].'\\'.$file->getBasename('.php');
            } else {
                preg_match('/^use ([\w\\\\]+\\\\'.$class.');/m', $source, $use);
                $class = $use[1] ?? $namespace[1].'\\'.$class;
            }

            $found[] = constant($class.'::'.$constant);
        }
    }

    expect($found)->not->toBeEmpty()->and(array_values(array_diff($found, $names)))->toBe([]);

    // The template of the privacy policy is built from the same list.
    $privacy = collect(DefaultPageTemplates::all())->firstWhere('slug', DefaultPageTemplates::PRIVACY_SLUG)['content'];
    expect($privacy)->toContain('7.1.')->toContain('shop_src')->toContain('shop_staff_device')->toContain('журнал входов');
});

it('honours a stored choice per category in the simple mode, of any version of the policy (CK-12)', function (): void {
    foreach (['2.0.0' => [false, false], '2.1.0' => [true, false], '2.0.1' => [false, true], '2.1.1' => [true, true]] as $cookie => [$analytics, $marketing]) {
        expect(consentTraces(consentVisit($cookie)))->toBe(consentExpected($analytics, $marketing, false), $cookie);
    }

    // A plain agreement and any other value outside the choice format: everything, as before.
    foreach (['1', 'junk'] as $cookie) {
        expect(consentTraces(consentVisit($cookie)))->toBe(consentExpected(true, true, false), $cookie);
    }
});

it('reads a spoiled or unknown versioned value as no choice in the simple mode (CK-03, CK-12, D-390)', function (): void {
    $unanswered = consentTraces(consentVisit(null));
    expect($unanswered)->toMatchArray(['source' => false, 'banner' => true]);

    foreach (['2.1', '2.0', '2.0.0 ', '2.0.0.1', '3.0.0'] as $cookie) {
        $response = consentVisit($cookie);

        expect(consentTraces($response))->toBe($unanswered, $cookie)
            ->and(app(ConsentState::class)->value())->toBe($cookie)
            ->and(app(ConsentState::class)->decided())->toBeFalse();
        // The counter waits for the answer, as without the cookie.
        $response->assertSee('data-pending', false);
    }
});

it('keeps a refusal without required consent, and applies none with the banner off (CK-01, CK-04, CK-12)', function (): void {
    metrika(['metrika_require_consent' => false]);
    expect(consentTraces(consentVisit('2.0.0')))->toBe(consentExpected(false, false, false));

    // Without a banner the shop does not ask, whatever the cookie holds.
    $everything = function (): void {
        foreach ([null, '2.0.0', '2.0', '1'] as $cookie) {
            expect(consentTraces(consentVisit($cookie)))->toBe(consentExpected(true, true, false), (string) $cookie);
        }

        $this->get('/cookie-settings')->assertNotFound();
        $this->post('/cookie-consent', ['choice' => 'necessary'])->assertNotFound();
        $this->post('/cookie-consent/page', ['choice' => 'necessary'])->assertNotFound();
    };

    metrika(banner: false);
    $everything->call($this);

    cookieChoiceMode(['cookie_banner_enabled' => false]);
    $everything->call($this);

    legalSettings(['cookie_mode' => CookieBannerMode::Simple, 'cookie_banner_enabled' => true, 'cookie_banner_text' => ' ']);
    $everything->call($this);

    // Turned back on, the stored refusal applies again.
    legalSettings(['cookie_banner_text' => 'Текст']);
    expect(consentTraces(consentVisit('2.0.0')))->toBe(consentExpected(false, false, false));
});

it('does not read a refused source cookie (CK-10, AN-15)', function (): void {
    consentVisit('1');
    cookieChoiceMode();

    $response = $this->withUnencryptedCookie(ConsentState::COOKIE, '2.0.0')->withCookie('shop_src', 'x')->get('/');
    expect(collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === 'shop_src')?->getExpiresTime())->toBe(1);
});

it('shows the banner in a preview and prints no counter there (CK-13)', function (): void {
    cookieChoiceMode();
    previewAs($this, guestGroup());

    $this->get('/')->assertSee('data-cookie-choice', false)->assertDontSee('data-counter-page', false)->assertDontSee('12345678', false);
});

it('works in the Mini App without the pasted code, the counter by its setting (CK-09, CK-13, D-390)', function (): void {
    cookieChoiceMode();
    connectTelegramBot(['miniapp_enabled' => true]);
    $account = TelegramAccount::factory()->create(['telegram_user_id' => 777]);
    $session = [TelegramMode::SESSION_KEY => true, TelegramMode::USER_KEY => 777, TelegramMode::ACCOUNT_KEY => $account->id];
    $page = fn (?string $cookie) => tap($this->withSession($session), function () use ($cookie): void {
        forgetCookies($this);
        $cookie === null ?: $this->withUnencryptedCookie(ConsentState::COOKIE, $cookie);
    })->get('/')->assertOk();

    $page(null)->assertSee('data-tg-topbar', false)->assertSee('data-cookie-choice', false)->assertSee('shop-above-nav-flush', false)
        ->assertDontSee('12345678', false)->assertDontSee('window.headCode', false)->assertDontSee('window.bodyCode', false);
    $page('2.1.1')->assertSee('data-metrika', false)->assertDontSee('window.headCode', false)->assertDontSee('window.bodyCode', false);

    metrika(['metrika_miniapp' => false]);
    $page('2.1.1')->assertDontSee('data-metrika', false);
    $this->withSession($session)->get('/tg/me')->assertSee('data-cookie-settings-link', false);

    // The simple mode: no pasted code there either.
    legalSettings(['cookie_mode' => CookieBannerMode::Simple]);
    $page('2.1.1')->assertDontSee('window.headCode', false)->assertDontSee('window.bodyCode', false);
});

it('adds no queries to the pages (CK-17, NF-166)', function (): void {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get('/')->assertOk();

        return count(DB::getQueryLog());
    };
    $this->get('/')->assertOk();
    $simple = $count();
    cookieChoiceMode();
    $this->get('/')->assertOk();

    expect($count())->toBe($simple);

    $this->get('/catalog')->assertOk();
    DB::flushQueryLog();
    $this->postJson('/cookie-consent', ['choice' => 'all'])->assertOk();
    expect(DB::getQueryLog())->toBe([]);
});
