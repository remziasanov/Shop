<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/telegram.php';

use App\Services\Telegram\MiniApp\MiniAppConfig;
use App\Settings\TelegramSettings;
use Illuminate\Foundation\Console\OptimizeCommand;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

/**
 * Tech debt of PR #64: the first storefront page after a deploy must not pay for the «Открыть в Telegram» base.
 */
it('warms the site link base when the Mini App links are on', function (): void {
    connectTelegramBot(['miniapp_enabled' => true, 'startapp_verified_at' => now()->toIso8601String()]);
    Cache::flush();

    $this->artisan('shop:warm-cache')->assertExitCode(0);

    expect(Cache::get(MiniAppConfig::SITE_LINK_CACHE_KEY))->toBe('https://t.me/test_shop_bot');
});

it('stores an empty base when the Mini App is off, so the page does not read the settings', function (): void {
    connectTelegramBot(['miniapp_enabled' => false]);
    Cache::flush();

    $this->artisan('shop:warm-cache')->assertExitCode(0);

    expect(Cache::has(MiniAppConfig::SITE_LINK_CACHE_KEY))->toBeTrue()
        ->and(Cache::get(MiniAppConfig::SITE_LINK_CACHE_KEY))->toBe('');
});

it('does not fail the deploy when the settings are unavailable', function (): void {
    // A fresh install before `migrate`: the settings table does not exist yet.
    Schema::drop('settings');
    app()->forgetInstance(MiniAppConfig::class);
    app()->forgetInstance(TelegramSettings::class);

    // `optimize` runs the command silently, so the failure must reach the log too.
    Log::shouldReceive('warning')->once()->withArgs(
        fn (string $message, array $context): bool => $message === 'Cache warm-up failed' && isset($context['exception'], $context['message']),
    );

    $this->artisan('shop:warm-cache')
        ->expectsOutputToContain('Кэш не прогрет')
        ->assertExitCode(0);
});

it('runs with `php artisan optimize`', function (): void {
    expect(ServiceProvider::$optimizeCommands)->toContain('shop:warm-cache');

    // Do not run the real `optimize` (it would leave cached config and routes behind): read its task list instead.
    $tasks = (new ReflectionMethod(OptimizeCommand::class, 'getOptimizeTasks'))->invoke(app(OptimizeCommand::class));

    expect($tasks)->toContain('shop:warm-cache');
});
