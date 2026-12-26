<?php

declare(strict_types=1);

use App\Enums\GiftCertificateStatus;
use App\Enums\ReferralStatus;
use App\Filament\Resources\Referrals\ReferralResource;
use App\Models\Customer;
use App\Models\GiftCertificate;
use App\Models\LoyaltyLot;
use App\Models\LoyaltyReferral;
use App\Models\Order;
use App\Models\User;
use App\Settings\LoyaltySettings;

/** NF-157: the demo data of stage 34, twice and back. */
it('creates certificates, accounts and an invitation with every switch off and removes them', function (): void {
    User::factory()->admin()->create();

    $this->artisan('shop:demo', ['--no-images' => true])->expectsOutputToContain('Коды демо-сертификатов')->assertSuccessful();

    $statuses = GiftCertificate::query()->orderBy('id')->get()->map(fn (GiftCertificate $c): array => [$c->status, $c->balance < $c->initial_amount]);
    $order = Order::query()->whereNotNull('gift_certificate_id')->firstOrFail();
    $settings = app(LoyaltySettings::class);
    $settings->refresh();

    expect($statuses->all())->toBe([[GiftCertificateStatus::Active, false], [GiftCertificateStatus::Active, true], [GiftCertificateStatus::Expired, true]])
        ->and($order->points_discount)->toBe('100.00')->and((float) $order->certificate_amount)->toBeGreaterThan(0)
        ->and(LoyaltyReferral::query()->sole()->status)->toBe(ReferralStatus::Qualified)
        ->and(LoyaltyLot::query()->whereNull('activated_at')->distinct()->count('customer_id'))->toBe(2)
        ->and(LoyaltyLot::query()->whereNotNull('activated_at')->distinct()->count('customer_id'))->toBe(2)
        ->and([$settings->certificates_enabled, $settings->points_enabled, $settings->referral_enabled])->toBe([false, false, false]);

    $count = fn (): array => [GiftCertificate::query()->count(), LoyaltyReferral::query()->count(), LoyaltyLot::query()->count(), Order::query()->count()];
    $first = $count();
    $this->artisan('shop:demo', ['--no-images' => true])->doesntExpectOutputToContain('Коды демо-сертификатов')->assertSuccessful();
    expect($count())->toBe($first);
    $this->artisan('shop:loyalty', ['--audit' => true])->assertSuccessful();

    // R1: the invitations page opens on the demo data, whose invitation has an order.
    $this->actingAs(User::query()->firstOrFail())->get(ReferralResource::getUrl('index'))->assertOk()
        ->assertSee(Order::query()->findOrFail(LoyaltyReferral::query()->sole()->order_id)->number);

    $this->artisan('shop:demo', ['--no-images' => true, '--fresh' => true])->expectsOutputToContain('Коды демо-сертификатов')->assertSuccessful();
    expect($count())->toBe($first)->and(Customer::query()->where('email', 'like', 'demo-customer-loyalty-%')->count())->toBe(2);
    $this->artisan('shop:loyalty', ['--audit' => true])->assertSuccessful();
});
