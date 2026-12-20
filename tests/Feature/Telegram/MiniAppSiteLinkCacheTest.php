<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/telegram.php';
require_once __DIR__.'/../../Support/sales.php';

use App\Services\Telegram\MiniApp\MiniAppConfig;
use App\Settings\TelegramSettings;
use Illuminate\Support\Facades\Cache;

const MASC_PHONE_AGENT = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148';

/**
 * TM-09: the «Открыть в Telegram» link must survive `cache:clear` (every deploy runs `optimize:clear`).
 */
it('rebuilds the site link base from the settings after the cache was cleared', function (): void {
    connectTelegramBot(['miniapp_enabled' => true, 'startapp_verified_at' => now()->toIso8601String()]);
    $product = sellable();

    Cache::flush();

    expect(app(MiniAppConfig::class)->siteLinkFor('p_'.$product->id))->toBe('https://t.me/test_shop_bot?startapp=p_'.$product->id);

    Cache::flush();

    $html = $this->withHeader('User-Agent', MASC_PHONE_AGENT)->get(route('product.show', $product->slug))->assertOk()->getContent();

    expect($html)->toContain('data-open-in-telegram')->toContain('?startapp=p_'.$product->id);
    expect(Cache::get(MiniAppConfig::SITE_LINK_CACHE_KEY))->toBe('https://t.me/test_shop_bot');
});

it('shows no link after the cache was cleared while the Mini App is off or not verified', function (bool $enabled, ?string $verifiedAt): void {
    connectTelegramBot(['miniapp_enabled' => $enabled, 'startapp_verified_at' => $verifiedAt]);
    $product = sellable();

    Cache::flush();

    expect(app(MiniAppConfig::class)->siteLinkFor('p_'.$product->id))->toBeNull();

    Cache::flush();

    $this->get(route('product.show', $product->slug))->assertOk()->assertDontSee('data-open-in-telegram', false);
})->with([
    'mini app off' => [false, '2026-01-01T00:00:00+00:00'],
    'not verified' => [true, null],
]);

it('does not read the settings when the base is cached', function (): void {
    connectTelegramBot(['miniapp_enabled' => true, 'startapp_verified_at' => now()->toIso8601String()]);
    app(MiniAppConfig::class)->rememberSiteLinkBase();

    // A config built on settings that would throw proves a cache hit does not touch them.
    $config = new MiniAppConfig(Mockery::mock(TelegramSettings::class));

    expect($config->siteLinkFor('c_1'))->toBe('https://t.me/test_shop_bot?startapp=c_1');
});
