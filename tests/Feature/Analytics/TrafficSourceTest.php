<?php

declare(strict_types=1);

use App\Enums\OrderType;
use App\Enums\SalesMode;
use App\Livewire\Storefront\CheckoutForm;
use App\Livewire\Storefront\InquiryForm;
use App\Livewire\Storefront\ReservationForm;
use App\Models\Order;
use App\Models\TelegramAccount;
use App\Models\User;
use App\Services\Analytics\TrafficSource;
use App\Services\Analytics\TrafficSourceResolver;
use App\Services\Orders\EditData;
use App\Services\Orders\EditItem;
use App\Services\Orders\OrderService;
use App\Settings\LegalSettings;
use App\Settings\MarketingSettings;
use App\Support\TelegramMode;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/**
 * The traffic source of the first visit (TZ 36.5, AN-13…AN-17, AN-19).
 */
beforeEach(function (): void {
    $this->withoutVite();
    resetFormGuard();
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0, 'reservation_hours' => 48, 'reservation_via_cart' => true]);
});

/** @return array<string, mixed>|null the source kept in the session */
function sessionSource(): ?array
{
    return session(TrafficSourceResolver::SESSION_KEY);
}

it('reads the source in the order of the rules (AN-13)', function (string $url, ?string $referrer, ?array $expected): void {
    config(['app.url' => 'https://shop.test', 'shop.extra_hosts' => ['shop.beget.tech']]);

    $this->get($url, array_filter(['Referer' => $referrer]))->assertOk();

    expect(sessionSource() === null ? null : [sessionSource()['utm_source'], sessionSource()['utm_medium']])->toBe($expected);
})->with([
    'labels win over yclid and the referrer' => ['/?utm_source=vk&utm_medium=social&yclid=1', 'https://google.com/', ['vk', 'social']],
    'yclid' => ['/?yclid=123456', 'https://google.com/', ['yandex', 'cpc']],
    'Yandex search' => ['/', 'https://yandex.ru/search/?text=x', ['yandex', 'organic']],
    'Google' => ['/', 'https://www.google.ru/', ['google', 'organic']],
    'Bing' => ['/', 'https://www.bing.com/search', ['bing', 'organic']],
    'Mail.ru' => ['/', 'https://go.mail.ru/search', ['mail.ru', 'organic']],
    'DuckDuckGo' => ['/', 'https://duckduckgo.com/', ['duckduckgo', 'organic']],
    'another site' => ['/', 'https://Blog.Example.org/post/1?utm=2', ['blog.example.org', 'referral']],
    'a Yandex service that is not the search' => ['/', 'https://market.yandex.ru/x', ['market.yandex.ru', 'referral']],
    'the own host' => ['/', 'https://www.shop.test/catalog', null],
    'a trusted extra host' => ['/', 'https://shop.beget.tech/', null],
    'a direct visit' => ['/', null, null],
    'an app referrer' => ['/', 'android-app://com.example/', null],
    'the installed app' => ['/?utm_source=pwa', null, null],
]);

it('cleans the values and keeps only the host and the path (AN-14)', function (): void {
    $this->get('/catalog?'.http_build_query([
        'utm_source' => '  Яндекс <script>"Директ"  ',
        'utm_medium' => str_repeat('я', 150),
        'utm_campaign' => "весна_2026.1:a/b|c+d-\x00\n",
        'utm_term' => '<>',
        'utm_content' => ['array'],
        'secret' => 'token',
    ]), ['Referer' => 'https://Partner.Example.com/path?session=abc'])->assertOk();

    expect(sessionSource())->toMatchArray([
        'utm_source' => 'Яндекс scriptДирект',
        'utm_medium' => str_repeat('я', 100),
        'utm_campaign' => 'весна_2026.1:a/b|c+d-',
        'utm_term' => null,
        'utm_content' => null,
        'referrer_host' => 'partner.example.com',
        'landing_path' => '/catalog',
    ])
        ->and(TrafficSource::label("\xff\xfe"))->toBeNull()
        ->and(TrafficSource::host('bad host'))->toBeNull()
        ->and(TrafficSource::host(str_repeat('a', 101)))->toBeNull()
        ->and(TrafficSource::path('/'.str_repeat('a', 300)))->toHaveLength(200)
        ->and(TrafficSource::path('/order/3f2b8a1e-1111-4222-8333-123456789abc'))->toBeNull();
});

it('keeps the first visit (AN-15)', function (): void {
    $this->get('/?utm_source=first&utm_medium=cpc')->assertOk();
    $this->get('/?utm_source=second')->assertOk();
    $this->get('/')->assertOk();

    expect(sessionSource()['utm_source'])->toBe('first');

    // A cookie of an earlier visit wins over a new label: nothing is stored again.
    session()->flush();
    $cookie = TrafficSource::from(['utm_source' => 'cookie', 'source_seen_at' => now()->getTimestamp()])->encode();
    $this->withCookie(TrafficSourceResolver::COOKIE, $cookie)->get('/?utm_source=third')->assertOk()->assertCookieMissing(TrafficSourceResolver::COOKIE);

    expect(sessionSource())->toBeNull();
});

it('writes the long cookie only after the consent, encrypted and HttpOnly (AN-15)', function (): void {
    $this->get('/?utm_source=vk&utm_campaign=Весна')->assertOk()->assertCookieMissing(TrafficSourceResolver::COOKIE);

    $response = $this->withUnencryptedCookie('cookie_consent', '1')->get('/')->assertOk();
    $cookie = $response->getCookie(TrafficSourceResolver::COOKIE, decrypt: false);

    expect($cookie)->not->toBeNull()
        ->and($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->getSameSite())->toBe('lax')
        ->and($cookie->getExpiresTime())->toBeGreaterThan(now()->addDays(89)->getTimestamp())
        ->and($cookie->getExpiresTime())->toBeLessThanOrEqual(now()->addDays(90)->getTimestamp())
        // Encrypted: the value is not readable.
        ->and($cookie->getValue())->not->toContain('vk')
        ->and(json_decode($response->getCookie(TrafficSourceResolver::COOKIE)->getValue(), true))->toMatchArray(['utm_source' => 'vk', 'utm_campaign' => 'Весна']);
});

it('writes the cookie at once when the shop shows no banner (AN-15)', function (): void {
    $legal = app(LegalSettings::class);
    $legal->cookie_banner_enabled = false;
    $legal->save();

    $this->get('/?utm_source=vk')->assertCookie(TrafficSourceResolver::COOKIE);
});

it('shortens long values until the cookie fits, in the fixed order (AN-15)', function (): void {
    $long = str_repeat('ы', 100);
    $source = TrafficSource::from([
        'utm_source' => $long, 'utm_medium' => $long, 'utm_campaign' => $long, 'utm_term' => $long, 'utm_content' => $long,
        'referrer_host' => str_repeat('a', 90).'.ru', 'landing_path' => '/'.str_repeat('ж', 199), 'source_seen_at' => now()->getTimestamp(),
    ]);
    $json = $source->encode();
    $data = json_decode($json, true);

    // The path goes first and entirely, then the content and the term are cut as far as needed; the rest stays whole.
    expect(strlen($json))->toBeLessThanOrEqual(1024)->toBeGreaterThan(1000)
        ->and($data)->not->toHaveKey('landing_path')
        ->and($data['utm_source'])->toBe($long)
        ->and($data['utm_medium'])->toBe($long)
        ->and(mb_strlen($data['utm_content'] ?? ''))->toBeLessThan(100)
        ->and(mb_check_encoding($json, 'UTF-8'))->toBeTrue()
        ->and($json)->toContain('ы');

    $four = str_repeat('𝐀', 100);
    $data = json_decode(TrafficSource::from(['utm_source' => $four, 'utm_medium' => $four, 'utm_campaign' => $four, 'utm_term' => $four, 'utm_content' => $four])->encode(), true);
    expect(array_keys($data))->toContain('utm_source', 'utm_medium')->not->toContain('utm_content', 'utm_term');

    $short = TrafficSource::from(['utm_source' => 'vk', 'landing_path' => '/'.str_repeat('a', 199)]);
    expect(json_decode($short->encode(), true)['landing_path'])->toHaveLength(200);
});

it('erases a cookie that cannot be read (AN-15)', function (string $value, bool $encrypted): void {
    $response = ($encrypted ? $this->withCookie(TrafficSourceResolver::COOKIE, $value) : $this->withUnencryptedCookie(TrafficSourceResolver::COOKIE, $value))
        ->get('/')->assertOk();

    expect($response->getCookie(TrafficSourceResolver::COOKIE, decrypt: false)?->getExpiresTime())->toBeLessThan(now()->getTimestamp());
})->with([
    'not encrypted' => ['{"utm_source":"x"}', false],
    'not JSON' => ['nonsense', true],
    'too long' => [json_encode(['utm_source' => str_repeat('a', 2000)]), true],
    'no source in it' => ['{"utm_medium":"x"}', true],
]);

it('writes nothing for robots, Livewire, JSON, the panel, /go/ and the /tg entry, or when switched off (AN-13)', function (): void {
    $this->get('/?utm_source=a', ['User-Agent' => 'Mozilla/5.0 (compatible; YandexBot/3.0)']);
    $this->get('/?utm_source=a', ['X-Livewire' => 'true']);
    $this->getJson('/search/suggest?q=abc&utm_source=a');
    $this->get('/'.config('shop.admin_path').'/login?utm_source=a');
    $this->get('/go/missing?utm_source=a');
    connectTelegramBot(['miniapp_enabled' => true]);
    $this->get('/tg?utm_source=a');
    $this->get('/robots.txt?utm_source=a');

    expect(sessionSource())->toBeNull();

    $settings = app(MarketingSettings::class);
    $settings->source_enabled = false;
    $settings->save();
    $this->get('/?utm_source=a')->assertOk()->assertCookieMissing(TrafficSourceResolver::COOKIE);

    expect(sessionSource())->toBeNull();
});

it('adds no queries (AN-19, NF-76)', function (): void {
    $count = function (string $url): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get($url)->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };
    $count('/');
    $plain = $count('/');
    session()->flush();

    expect($count('/?utm_source=vk'))->toBeLessThanOrEqual($plain);
});

it('puts the source into an order, a reservation and an inquiry, also before the consent (AN-16)', function (): void {
    $this->get('/catalog?utm_source=vk&utm_medium=social&utm_campaign=Весна', ['Referer' => 'https://vk.com/away'])->assertOk();

    $checkout = livewireWithCart(CheckoutForm::class, cartWith(sellable(['sales_mode' => SalesMode::Cart, 'stock_qty' => 5])));
    $this->travel(5)->seconds();
    fillCheckout($checkout)->call('submit')->assertHasNoErrors();

    foreach ([[ReservationForm::class, SalesMode::Both], [InquiryForm::class, SalesMode::Inquiry]] as [$form, $mode]) {
        resetFormGuard();
        $component = Livewire::test($form, ['productId' => sellable(['sales_mode' => $mode, 'stock_qty' => 5])->id]);
        $this->travel(5)->seconds();
        $component->set('name', 'Иван')->set('phone', '8 900 123-45-67')->set('consent', true)->call('submit')->assertHasNoErrors();
    }

    $orders = Order::query()->orderBy('id')->get();

    expect($orders->pluck('type')->all())->toBe([OrderType::Order, OrderType::Reservation, OrderType::Inquiry]);

    foreach ($orders as $order) {
        expect([$order->utm_source, $order->utm_medium, $order->utm_campaign, $order->referrer_host, $order->landing_path])
            ->toBe(['vk', 'social', 'Весна', 'vk.com', '/catalog'])
            ->and($order->source_seen_at)->not->toBeNull()
            ->and($order->source_seen_at->diffInMinutes(now(), true))->toBeLessThan(5);
    }
});

it('gives both requests of a mixed checkout one snapshot and prefers the cookie (AN-16, MR-11)', function (): void {
    $this->get('/?utm_source=session')->assertOk();
    Livewire::withCookie(TrafficSourceResolver::COOKIE, TrafficSource::from(['utm_source' => 'cookie'])->encode());
    $component = livewireWithCart(CheckoutForm::class, cartWith(
        sellable(['sales_mode' => SalesMode::Cart, 'stock_qty' => 5]),
        sellable(['sales_mode' => SalesMode::Reservation, 'stock_qty' => 5]),
    ));
    $this->travel(5)->seconds();
    fillCheckout($component)->call('submit')->assertHasNoErrors();

    expect(Order::query()->pluck('utm_source')->all())->toBe(['cookie', 'cookie']);
});

it('copies the source of an inquiry to the order made from it and keeps it through edits (AN-16)', function (): void {
    $inquiry = Order::factory()->inquiry()->withSource('vk')->create(['referrer_host' => 'vk.com']);
    $product = sellable(['stock_qty' => 5]);
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    $inquiry->refresh();
    $base = new EditData([new EditItem(null, $product->id, null, 1)], 'Иван', '+79001234567', null, 'Самовывоз', null, 0, 0);

    $order = app(OrderService::class)->createFromInquiry($inquiry, $inquiry->version, $base, $admin);

    expect([$order->refresh()->utm_source, $order->referrer_host, $order->landing_path])->toBe(['vk', 'vk.com', '/']);
});

it('leaves the promo link and the channel as they were (AN-17)', function (): void {
    $link = promoLink();
    $this->get('/?utm_source=vk')->assertOk();
    Livewire::withCookie('shop_pl', (string) $link->id);
    $component = livewireWithCart(CheckoutForm::class, cartWith(sellable(['sales_mode' => SalesMode::Cart, 'stock_qty' => 5])));
    $this->travel(5)->seconds();
    fillCheckout($component)->call('submit')->assertHasNoErrors();
    $order = Order::query()->firstOrFail();

    expect([$order->promo_link_id, $order->channel->value, $order->utm_source])->toBe([$link->id, 'web', 'vk']);
});

it('remembers the labels of a promo link target (AN-17)', function (): void {
    $link = promoLink(['utm_source' => 'flyer', 'utm_medium' => 'qr']);
    $target = $this->get(route('promo-link', $link->slug))->assertRedirect()->headers->get('Location');

    expect(sessionSource())->toBeNull();

    $this->get($target)->assertOk();

    expect([sessionSource()['utm_source'], sessionSource()['utm_medium']])->toBe(['flyer', 'qr']);
});

it('works in the Mini App with a partitioned cookie (AN-15)', function (): void {
    connectTelegramBot(['miniapp_enabled' => true]);
    $account = TelegramAccount::factory()->create(['telegram_user_id' => 777]);
    $session = [TelegramMode::SESSION_KEY => true, TelegramMode::USER_KEY => 777, TelegramMode::ACCOUNT_KEY => $account->id];

    $cookie = $this->withSession($session)->withUnencryptedCookie('cookie_consent', '1')
        ->get('https://localhost/?utm_source=telegram&utm_medium=bot')->assertOk()
        ->getCookie(TrafficSourceResolver::COOKIE, decrypt: false);

    expect([$cookie?->getSameSite(), $cookie?->isSecure(), $cookie?->isPartitioned()])->toBe(['none', true, true]);
});
