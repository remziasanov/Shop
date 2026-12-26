<?php

declare(strict_types=1);

use App\Models\Customer;
use App\Models\LoyaltyReferral;
use App\Models\Order;
use App\Services\Loyalty\ReferralBinding;
use App\Settings\LoyaltySettings;

/**
 * Switches «Приведи друга» on with points and a real (stubbed) verification provider.
 *
 * @param  array<string, mixed>  $values
 */
function referralOn(array $values = []): LoyaltySettings
{
    enablePhoneVerification();

    return pointsOn(['referral_enabled' => true, ...$values]);
}

/**
 * A customer with a confirmed e-mail and phone.
 *
 * @param  array<string, mixed>  $attributes
 */
function verifiedCustomer(array $attributes = []): Customer
{
    static $number = 0;
    $number++;

    return Customer::factory()->create($attributes + [
        'phone' => sprintf('+7905%07d', $number), 'phone_verified_at' => now(),
        // A network of its own: the same IP is a sign of review.
        'consent_ip' => sprintf('198.51.%d.%d', intdiv($number, 250) % 250, $number % 250),
    ]);
}

/** A friend who registered by the link of `$referrer`. */
function invite(Customer $referrer, ?Customer $friend = null): LoyaltyReferral
{
    $friend ??= verifiedCustomer();
    $referral = app(ReferralBinding::class)->bind($friend, $referrer);
    expect($referral)->not->toBeNull();

    return $referral;
}

/** A completed order of the friend of `$price` rubles from the friend's own account. */
function friendOrder(Customer $friend, string $price = '1500.00', array $changes = []): Order
{
    return completeOrder(buy($friend, cartWith(sellable(['base_price' => $price])), 0, $changes + [
        'email' => $friend->email, 'phone' => (string) $friend->phone,
    ]));
}
