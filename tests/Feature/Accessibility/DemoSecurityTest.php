<?php

declare(strict_types=1);

use App\Models\CookieConsent;
use App\Models\CookieConsentText;
use App\Models\StaffSignIn;
use App\Models\User;
use App\Services\Demo\DemoSecuritySeeder;
use App\Settings\AppearanceSettings;
use App\Settings\LegalSettings;
use App\Settings\SecuritySettings;

/*
 * NF-171: the demo lines of the sign-in and consent journals: made through the services with every switch off,
 * idempotent, removed by --fresh, and nothing else is touched.
 */

it('adds the demo journal lines once and removes only them', function (): void {
    StaffSignIn::factory()->create(['login_hash' => 'own-line']);
    CookieConsent::factory()->create();

    $seeder = app(DemoSecuritySeeder::class);
    $seeder->run();
    $seeder->run();

    expect(StaffSignIn::query()->count())->toBe(DemoSecuritySeeder::SIGN_INS + 1)
        ->and(CookieConsent::query()->count())->toBe(DemoSecuritySeeder::CONSENTS + 1)
        ->and(StaffSignIn::query()->where('new_device', true)->count())->toBe(1)
        ->and(StaffSignIn::query()->where('result', 'locked')->count())->toBe(1)
        ->and(app(SecuritySettings::class)->sign_in_journal_enabled)->toBeFalse()
        ->and(app(SecuritySettings::class)->two_factor_enabled)->toBeFalse()
        ->and(app(LegalSettings::class)->cookie_journal_enabled)->toBeFalse()
        ->and(app(AppearanceSettings::class)->a11y_high_contrast)->toBeFalse()
        ->and(User::query()->count())->toBe(0);

    foreach (CookieConsent::query()->where('user_agent', 'like', '%ShopDemo%')->pluck('ip') as $ip) {
        expect($ip)->toBe('192.0.2.0');
    }

    $seeder->fresh();

    expect(StaffSignIn::query()->pluck('login_hash')->all())->toBe(['own-line'])
        ->and(CookieConsent::query()->count())->toBe(1)
        ->and(CookieConsentText::query()->whereIn('hash', CookieConsent::query()->select('text_hash'))->count())->toBe(CookieConsentText::query()->count());
});

it('comes with shop:demo and goes with --fresh (NF-171)', function (): void {
    $this->artisan('shop:demo', ['--no-images' => true])->assertSuccessful();
    $this->artisan('shop:demo', ['--no-images' => true])->assertSuccessful();

    expect(StaffSignIn::query()->count())->toBe(DemoSecuritySeeder::SIGN_INS)
        ->and(CookieConsent::query()->count())->toBe(DemoSecuritySeeder::CONSENTS);

    $this->artisan('shop:demo', ['--no-images' => true, '--fresh' => true, '--limit' => 1])->assertSuccessful();

    expect(StaffSignIn::query()->count())->toBe(0)->and(CookieConsent::query()->count())->toBe(0);
});
