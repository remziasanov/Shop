<?php

declare(strict_types=1);

use App\Enums\LoyaltyOperation;
use App\Enums\PhoneVerificationDriver;
use App\Enums\ReferralReject;
use App\Enums\ReferralStatus;
use App\Enums\ReferralSuspicious;
use App\Exceptions\ReturnException;
use App\Mail\CustomerCodeMail;
use App\Models\AdminAuditEntry;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\LoyaltyLot;
use App\Models\LoyaltyReferral;
use App\Models\LoyaltyTransaction;
use App\Models\Order;
use App\Models\User;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Customers\CustomerAuthService;
use App\Services\Loyalty\LoyaltyAudit;
use App\Services\Loyalty\ReferralAttribution;
use App\Services\Loyalty\ReferralBinding;
use App\Services\Loyalty\ReferralFeatures;
use App\Services\Loyalty\ReferralModeration;
use App\Services\Returns\ReturnService;
use App\Settings\LoyaltySettings;
use App\Settings\PhoneVerificationSettings;
use App\Settings\TelegramSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

beforeEach(function (): void {
    Mail::fake();
    sales(['min_order_amount' => 0]);
    returnsOn();
});

function referralOf(Customer $friend): LoyaltyReferral
{
    return LoyaltyReferral::query()->where('friend_id', $friend->id)->firstOrFail();
}

function codeOf(Customer $customer): string
{
    $customer->forceFill(['referral_code' => 'ABCDEFGH'])->save();

    return 'ABCDEFGH';
}

it('works only with points on and a verified phone available (LP-36)', function (): void {
    $features = fn (): ReferralFeatures => app(ReferralFeatures::class);
    pointsOn(['referral_enabled' => true]);
    expect($features()->enabled())->toBeFalse()->and($features()->missing())->toBe(['phone']);

    // The log driver is not a real provider.
    enablePhoneVerification(['driver' => PhoneVerificationDriver::Log->value]);
    expect($features()->enabled())->toBeFalse();

    enablePhoneVerification(['driver' => PhoneVerificationDriver::SmsAero->value]);
    expect($features()->enabled())->toBeTrue();

    pointsOn(['points_enabled' => false]);
    expect($features()->enabled())->toBeFalse()->and($features()->missing())->toBe(['points']);

    pointsOn();
    $settings = app(PhoneVerificationSettings::class);
    $settings->enabled = false;
    $settings->save();
    expect($features()->enabled())->toBeFalse();

    // TG-09: the Mini App hands over a verified number.
    $telegram = app(TelegramSettings::class);
    $telegram->miniapp_enabled = true;
    $telegram->bot_token = '1:token';
    $telegram->save();
    expect($features()->enabled())->toBeTrue();
});

it('sets the mark by the link only for a known code, keeps the first one and gives nothing away (LP-37, LP-38)', function (): void {
    referralOn();
    $anna = verifiedCustomer();
    $other = verifiedCustomer(['referral_code' => 'HGFEDCBA']);
    $code = codeOf($anna);

    $response = $this->get('/r/'.strtolower($code))->assertRedirect(route('home'))->assertHeader('X-Robots-Tag', 'noindex');
    $mark = $response->getCookie(ReferralAttribution::COOKIE);
    expect($mark)->not->toBeNull()->and($mark->isHttpOnly())->toBeTrue()->and($mark->getSameSite())->toBe('lax')
        ->and($mark->getValue())->toStartWith($anna->id.'.')
        ->and($mark->getExpiresTime())->toBeGreaterThan(now()->addDays(29)->getTimestamp());

    // First touch: another link does not replace it. (The test keeps queued cookies between requests.)
    app('cookie')->flushQueuedCookies();
    $again = $this->withCookie(ReferralAttribution::COOKIE, $mark->getValue())->get('/r/HGFEDCBA');
    expect($again->getCookie(ReferralAttribution::COOKIE))->toBeNull();

    // An expired mark is replaced.
    app('cookie')->flushQueuedCookies();
    $this->travel(31)->days();
    expect($this->withCookie(ReferralAttribution::COOKIE, $mark->getValue())->get('/r/HGFEDCBA')->getCookie(ReferralAttribution::COOKIE)->getValue())
        ->toStartWith($other->id.'.');
});

it('answers the same without a mark for unknown, own, blocked and switched off (LP-36, LP-37)', function (string $case): void {
    referralOn();
    $anna = verifiedCustomer();
    $code = codeOf($anna);

    match ($case) {
        'unknown' => $code = 'ZZZZZZZZ',
        'own' => signInCustomer($this, $anna),
        'blocked' => $anna->forceFill(['is_blocked' => true])->save(),
        'off' => pointsOn(['referral_enabled' => false]),
        'no phone' => $anna->forceFill(['phone_verified_at' => null])->save(),
    };

    $response = $this->get('/r/'.$code)->assertRedirect(route('home'))->assertHeader('X-Robots-Tag', 'noindex');
    expect($response->getCookie(ReferralAttribution::COOKIE))->toBeNull();
})->with(['unknown', 'own', 'blocked', 'off', 'no phone']);

it('limits the link to 60 requests a minute per client', function (): void {
    referralOn();

    for ($i = 0; $i < 60; $i++) {
        $this->get('/r/ZZZZZZZZ')->assertRedirect();
    }

    $this->get('/r/ZZZZZZZZ')->assertStatus(429);
});

it('binds only a new registration, once, and removes the mark (LP-39)', function (): void {
    referralOn();
    $anna = verifiedCustomer();
    $code = codeOf($anna);
    $mark = $this->get('/r/'.$code)->getCookie(ReferralAttribution::COOKIE)->getValue();

    $this->withCookie(ReferralAttribution::COOKIE, $mark)->post(route('customer.register.store'), registrationBody(['email' => 'boris@example.com']))
        ->assertRedirect(route('customer.confirm'));
    expect(LoyaltyReferral::query()->count())->toBe(0);

    $sent = Mail::queued(CustomerCodeMail::class)->last();
    $confirmed = $this->withCookie(ReferralAttribution::COOKIE, $mark)->post(route('customer.confirm.store'), ['email' => 'boris@example.com', 'code' => $sent->code]);
    $boris = Customer::query()->where('email', 'boris@example.com')->firstOrFail();

    expect(referralOf($boris)->referrer_id)->toBe($anna->id)->and(referralOf($boris)->status)->toBe(ReferralStatus::Registered)
        ->and($confirmed->getCookie(ReferralAttribution::COOKIE, false)->getExpiresTime())->toBeLessThan(now()->getTimestamp())
        ->and(app(LoyaltySettings::class)->referral_used_at)->not->toBeNull();

    // A customer has one inviter, for ever.
    expect(app(ReferralBinding::class)->bind($boris, verifiedCustomer()))->toBeNull()
        ->and(LoyaltyReferral::query()->count())->toBe(1);

    // An account that was registered before cannot become a friend by signing in.
    $old = verifiedCustomer();
    app(CustomerAuthService::class)->updateProfile($old, $old->name, (string) $old->phone, true);
    expect(LoyaltyReferral::query()->where('friend_id', $old->id)->exists())->toBeFalse();
});

it('pays both after the first completed order of the minimum sum, once, with waiting lots (LP-40, LP-42)', function (): void {
    referralOn();
    $anna = verifiedCustomer();
    $boris = verifiedCustomer();
    invite($anna, $boris);

    $order = buy($boris, cartWith(sellable(['base_price' => '1500.00'])), 0, ['email' => $boris->email, 'phone' => (string) $boris->phone]);
    expect(referralOf($boris)->status)->toBe(ReferralStatus::Registered);
    completeOrder($order);

    $referral = referralOf($boris);
    expect($referral->status)->toBe(ReferralStatus::Qualified)->and($referral->order_id)->toBe($order->id)
        ->and([$referral->friend_points, $referral->referrer_points])->toBe([300, 300])
        ->and($referral->friend_phone_hash)->toHaveLength(64)->not->toContain((string) $boris->phone)
        ->and(pointsAccount($anna)->pending)->toBe(300)->and(pointsAccount($anna)->balance)->toBe(0)
        // 75 of the order itself and 300 of the bonus.
        ->and(pointsAccount($boris)->pending)->toBe(375);
    expectSoundPoints($anna, $boris);

    // The second order earns no bonus.
    friendOrder($boris);
    expect(LoyaltyTransaction::query()->where('kind', LoyaltyOperation::ReferralReferrer->value)->count())->toBe(1);

    $this->travel(15)->days();
    $this->artisan('shop:loyalty')->assertSuccessful();
    expect(referralOf($boris)->status)->toBe(ReferralStatus::Rewarded)->and(pointsAccount($anna)->balance)->toBe(300);
    $this->artisan('shop:loyalty', ['--audit' => true])->assertSuccessful();
});

it('refuses a first order below the minimum and gives no second chance (LP-40)', function (): void {
    referralOn();
    $anna = verifiedCustomer();
    $boris = verifiedCustomer();
    invite($anna, $boris);
    friendOrder($boris, '900.00');

    expect(referralOf($boris)->reject_reason)->toBe(ReferralReject::SmallOrder);
    friendOrder($boris);
    expect(LoyaltyLot::query()->where('customer_id', $anna->id)->count())->toBe(0);
});

it('waits for the phone of the friend and pays when it is verified in time (LP-40)', function (): void {
    referralOn();
    $anna = verifiedCustomer();
    $boris = verifiedCustomer(['phone_verified_at' => null]);
    invite($anna, $boris);
    friendOrder($boris);

    expect(referralOf($boris)->status)->toBe(ReferralStatus::Registered)->and(referralOf($boris)->order_id)->not->toBeNull()
        ->and(LoyaltyLot::query()->where('customer_id', $anna->id)->count())->toBe(0);

    app(CustomerAuthService::class)->markPhoneVerified($boris->refresh());
    expect(referralOf($boris)->status)->toBe(ReferralStatus::Qualified)->and(pointsAccount($anna)->pending)->toBe(300);
    expectSoundPoints($anna, $boris);
});

it('closes the invitation when the term of the first order passed (LP-41)', function (): void {
    referralOn(['referral_order_days' => 10]);
    $anna = verifiedCustomer();
    $late = verifiedCustomer();
    $unverified = verifiedCustomer(['phone_verified_at' => null]);
    $silent = verifiedCustomer();
    invite($anna, $late);
    invite($anna, $unverified);
    invite($anna, $silent);
    friendOrder($unverified);
    $this->travel(11)->days();
    friendOrder($late);

    expect(referralOf($late)->reject_reason)->toBe(ReferralReject::Expired);
    $this->artisan('shop:loyalty')->assertSuccessful();
    expect(referralOf($silent)->reject_reason)->toBe(ReferralReject::Expired)
        ->and(referralOf($unverified)->reject_reason)->toBe(ReferralReject::Expired);
});

it('refuses hard cases at once (LP-41)', function (string $case, ReferralReject $reason): void {
    referralOn(['referral_suspicious' => ReferralSuspicious::Ignore]);
    $anna = verifiedCustomer();
    $boris = verifiedCustomer();

    match ($case) {
        'own phone' => $boris->forceFill(['phone' => $anna->phone])->save(),
        'phone of another account' => verifiedCustomer(['phone' => $boris->phone]),
        'guest orders before' => Order::factory()->create(['customer_email' => $boris->email, 'created_at' => now()->subDay()]),
        'phone ordered before' => Order::factory()->create(['customer_phone' => $boris->phone, 'created_at' => now()->subDay()]),
        'blocked referrer' => $anna->forceFill(['is_blocked' => true])->save(),
    };

    $referral = invite($anna, $boris->refresh());

    expect($referral->refresh()->status)->toBe(ReferralStatus::Rejected)->and($referral->reject_reason)->toBe($reason);
})->with([
    'own phone' => ['own phone', ReferralReject::SelfInvite],
    'phone of another account' => ['phone of another account', ReferralReject::PhoneReused],
    'guest orders before' => ['guest orders before', ReferralReject::ExistingCustomer],
    'phone ordered before' => ['phone ordered before', ReferralReject::ExistingCustomer],
    'blocked referrer' => ['blocked referrer', ReferralReject::Blocked],
]);

it('refuses a number that has earned a bonus already, even after the account was erased (LP-41, NF-154)', function (): void {
    referralOn();
    $anna = verifiedCustomer();
    $boris = verifiedCustomer();
    $phone = (string) $boris->phone;
    invite($anna, $boris);
    friendOrder($boris);
    app(CustomerAnonymizer::class)->anonymize($boris->refresh());

    expect(referralOf($boris)->friend_phone_hash)->not->toBeNull();

    $again = verifiedCustomer(['phone' => $phone]);
    expect(invite(verifiedCustomer(), $again)->refresh()->reject_reason)->toBe(ReferralReject::PhoneReused);
});

it('handles suspicious signs by the setting (LP-41)', function (ReferralSuspicious $setting, ReferralStatus $status): void {
    referralOn(['referral_suspicious' => $setting]);
    $anna = verifiedCustomer(['consent_ip' => '203.0.113.7']);
    $galina = verifiedCustomer(['consent_ip' => '203.0.113.7']);

    $referral = invite($anna, $galina)->refresh();

    expect($referral->status)->toBe($status)
        ->and($referral->review_flags)->toBe($setting === ReferralSuspicious::Ignore ? null : 'same_ip');
})->with([
    [ReferralSuspicious::Review, ReferralStatus::Review],
    [ReferralSuspicious::Reject, ReferralStatus::Rejected],
    [ReferralSuspicious::Ignore, ReferralStatus::Registered],
]);

it('compares IPv6 by /64, addresses without punctuation and orders paid by gift (LP-41)', function (): void {
    referralOn();
    $anna = verifiedCustomer(['consent_ip' => '2001:db8:1:2::1']);
    $friend = verifiedCustomer(['consent_ip' => '2001:db8:1:2:ffff::9']);
    expect(invite($anna, $friend)->refresh()->status)->toBe(ReferralStatus::Review);

    $maria = verifiedCustomer();
    Order::factory()->create(['customer_id' => $maria->id, 'delivery_address' => 'г. Тестоград, ул. Примерная, д. 1']);
    $igor = verifiedCustomer();
    invite($maria, $igor);
    completeOrder(buy($igor, cartWith(sellable(['base_price' => '1500.00'])), 0, ['email' => $igor->email, 'phone' => (string) $igor->phone,
        'deliveryKey' => courierKey(), 'address' => 'Г.ТЕСТОГРАД УЛ ПРИМЕРНАЯ Д1', 'ip' => '203.0.113.50']));
    expect(referralOf($igor)->status)->toBe(ReferralStatus::Review)->and(referralOf($igor)->review_flags)->toBe('same_address');

    pointsOn(['points_spend_limit_percent' => 99]);
    $olga = verifiedCustomer();
    $pavel = verifiedCustomer();
    invite($olga, $pavel);
    givePoints($pavel, 1500);
    completeOrder(buy($pavel, cartWith(sellable(['base_price' => '1500.00'])), 1400, ['email' => $pavel->email, 'phone' => (string) $pavel->phone]));
    // The base after points is below the minimum of 1 000 ₽ with 99 %, so lower it to see the sign.
    expect(referralOf($pavel)->reject_reason)->toBe(ReferralReject::SmallOrder);
});

it('lets the administrator approve or reject, not the manager (LP-45, NF-149)', function (): void {
    referralOn();
    $admin = User::factory()->admin()->create();
    $manager = User::factory()->manager()->create();
    $anna = verifiedCustomer(['consent_ip' => '203.0.113.7']);
    $galina = verifiedCustomer(['consent_ip' => '203.0.113.7']);
    invite($anna, $galina);
    friendOrder($galina);
    $referral = referralOf($galina);
    expect($referral->status)->toBe(ReferralStatus::Review)->and(LoyaltyLot::query()->where('customer_id', $anna->id)->count())->toBe(0);

    $moderation = app(ReferralModeration::class);
    expect(fn () => $moderation->approve($manager, $referral->id))->toThrow(AuthorizationException::class)
        ->and(fn () => $moderation->reject($manager, $referral->id))->toThrow(AuthorizationException::class);

    $moderation->approve($admin, $referral->id);
    $referral->refresh();
    expect($referral->status)->toBe(ReferralStatus::Qualified)->and($referral->decided_by_user_id)->toBe($admin->id)
        ->and(pointsAccount($anna)->pending)->toBe(300)
        ->and(AdminAuditEntry::query()->where('action', 'referral.approved')->count())->toBe(1);

    $moderation->reject($admin, $referral->id);
    expect($referral->refresh()->reject_reason)->toBe(ReferralReject::Manual)->and(pointsAccount($anna)->pending)->toBe(0)
        ->and(pointsAccount($galina)->pending)->toBe(75)
        ->and(AdminAuditEntry::query()->where('action', 'referral.rejected')->count())->toBe(1);
    expectSoundPoints($anna, $galina);
});

it('keeps the approved invitation without an order open for the usual path (LP-45)', function (): void {
    referralOn();
    $anna = verifiedCustomer(['consent_ip' => '203.0.113.7']);
    $galina = verifiedCustomer(['consent_ip' => '203.0.113.7']);
    $referral = invite($anna, $galina);
    app(ReferralModeration::class)->approve(User::factory()->admin()->create(), $referral->id);
    expect($referral->refresh()->status)->toBe(ReferralStatus::Registered);

    friendOrder($galina);
    expect($referral->refresh()->status)->toBe(ReferralStatus::Qualified);
});

it('cancels the bonus on a return inside the waiting time, not after it (LP-42)', function (): void {
    referralOn();
    $anna = verifiedCustomer();
    $dima = verifiedCustomer();
    invite($anna, $dima);
    $order = friendOrder($dima);
    returned($order, [1]);

    expect(referralOf($dima)->status)->toBe(ReferralStatus::Rejected)->and(referralOf($dima)->reject_reason)->toBe(ReferralReject::Returned)
        ->and(pointsAccount($anna)->pending)->toBe(0)->and(pointsAccount($dima)->pending)->toBe(0);
    expectSoundPoints($anna, $dima);

    // The next order gives nothing.
    friendOrder($dima);
    expect(pointsAccount($anna)->pending)->toBe(0);

    $vera = verifiedCustomer();
    invite($anna, $vera);
    $second = friendOrder($vera);
    $this->travel(15)->days();
    returned($second, [1]);
    expect(referralOf($vera)->status)->not->toBe(ReferralStatus::Rejected)->and(pointsAccount($anna)->balance)->toBe(300);
    expectSoundPoints($anna, $vera);
});

it('keeps a cancelled bonus cancelled when the return is undone, unless the setting says otherwise (LP-42)', function (): void {
    referralOn();
    $admin = returnAdmin();
    $anna = verifiedCustomer();
    $boris = verifiedCustomer();
    invite($anna, $boris);
    $order = friendOrder($boris);
    $return = returned($order, [1], [], $admin);
    app(ReturnService::class)->cancel($return->id, 'Ошибка', $return->refresh()->version, $admin);

    expect(referralOf($boris)->reject_reason)->toBe(ReferralReject::Returned)->and(pointsAccount($anna)->pending)->toBe(0)
        ->and(AdminAuditEntry::query()->where('action', 'referral.bonus_restored')->count())->toBe(0);
    expectSoundPoints($anna, $boris);
});

it('makes the cancelled lots again with the rest of the waiting time when the setting is on (LP-42)', function (): void {
    referralOn(['referral_restore_on_return_cancel' => true]);
    $admin = returnAdmin();
    $anna = verifiedCustomer();
    $boris = verifiedCustomer();
    invite($anna, $boris);
    $order = friendOrder($boris);
    $lot = fn (): LoyaltyLot => LoyaltyLot::query()->where('customer_id', $anna->id)->orderByDesc('id')->firstOrFail();
    $original = $lot();

    foreach ([1, 2] as $round) {
        $this->travel(3)->days();
        $return = returned($order->refresh(), [1], [], $admin);
        expect(referralOf($boris)->status)->toBe(ReferralStatus::Rejected)->and(pointsAccount($anna)->pending)->toBe(0);
        app(ReturnService::class)->cancel($return->id, 'Ошибка', $return->refresh()->version, $admin);

        expect(referralOf($boris)->status)->toBe(ReferralStatus::Qualified)->and(referralOf($boris)->reject_reason)->toBeNull()
            ->and(pointsAccount($anna)->pending)->toBe(300)->and(pointsAccount($boris)->pending)->toBe(375)
            ->and($lot()->id)->not->toBe($original->id)
            ->and($lot()->available_at->equalTo($original->available_at))->toBeTrue()
            ->and($lot()->activated_at)->toBeNull()
            ->and(AdminAuditEntry::query()->where('action', 'referral.bonus_restored')->count())->toBe($round);
        expectSoundPoints($anna, $boris);
    }

    // A second cancellation of the same return is refused and changes nothing.
    expect(fn () => app(ReturnService::class)->cancel($return->id, 'Ещё раз', $return->refresh()->version, $admin))->toThrow(ReturnException::class)
        ->and(pointsAccount($anna)->pending)->toBe(300);

    $this->travel(15)->days();
    $this->artisan('shop:loyalty')->assertSuccessful();
    expect(referralOf($boris)->status)->toBe(ReferralStatus::Rewarded)->and(pointsAccount($anna)->balance)->toBe(300);
    $this->artisan('shop:loyalty', ['--audit' => true])->assertSuccessful();
});

it('keeps the bonus after a partial return that leaves enough (LP-42)', function (): void {
    referralOn();
    $anna = verifiedCustomer();
    $boris = verifiedCustomer();
    invite($anna, $boris);
    actAsBuyer($boris);
    $cart = cartWith(sellable(['base_price' => '1500.00']), sellable(['base_price' => '500.00']));
    $order = completeOrder(buy($boris, $cart, 0, ['email' => $boris->email, 'phone' => (string) $boris->phone]));
    returned($order, [1 => 1]);
    expect(referralOf($boris)->status)->toBe(ReferralStatus::Qualified);

    returned($order->refresh(), [0 => 1]);
    expect(referralOf($boris)->reject_reason)->toBe(ReferralReject::Returned)->and(pointsAccount($anna)->pending)->toBe(0);
    expectSoundPoints($anna, $boris);
});

it('pays the friend but not the referrer over the monthly and total limits (LP-43)', function (string $limit): void {
    referralOn([$limit => 1]);
    $anna = verifiedCustomer();

    foreach (range(1, 2) as $i) {
        $friend = verifiedCustomer();
        invite($anna, $friend);
        friendOrder($friend);
    }

    $second = referralOf($friend);
    expect($second->status)->toBe(ReferralStatus::Qualified)->and($second->referrer_points)->toBe(0)
        ->and($second->friend_points)->toBe(300)->and($second->reject_reason)->toBe(ReferralReject::Limit)
        ->and(pointsAccount($anna)->pending)->toBe(300);
    expectSoundPoints($anna, $friend);
})->with(['referral_monthly_limit', 'referral_total_limit']);

it('gives nothing to a side whose group takes no part in points', function (): void {
    referralOn();
    $wholesale = CustomerGroup::factory()->create(['loyalty_multiplier' => '0']);
    $anna = verifiedCustomer();
    $friend = verifiedCustomer(['customer_group_id' => $wholesale->id]);
    invite($anna, $friend);
    friendOrder($friend);

    expect(referralOf($friend)->friend_points)->toBe(0)->and(referralOf($friend)->referrer_points)->toBe(300);
    expectSoundPoints($anna, $friend);
});

it('erases either side: signs gone, open invitations refused, waiting lots of the other side cancelled (NF-154)', function (): void {
    referralOn();
    $anna = verifiedCustomer(['referral_code' => 'ABCDEFGH', 'consent_ip' => '203.0.113.9']);
    $boris = verifiedCustomer(['consent_ip' => '203.0.113.9']);
    $vera = verifiedCustomer();
    invite($anna, $boris);
    invite($anna, $vera);
    friendOrder($vera);
    expect(referralOf($boris)->status)->toBe(ReferralStatus::Review)->and(pointsAccount($anna)->pending)->toBe(300);

    app(CustomerAnonymizer::class)->anonymize($anna->refresh());

    foreach ([$boris, $vera] as $friend) {
        expect(referralOf($friend)->status)->toBe(ReferralStatus::Rejected)->and(referralOf($friend)->reject_reason)->toBe(ReferralReject::Blocked)
            ->and(referralOf($friend)->review_flags)->toBeNull();
    }

    expect($anna->refresh()->referral_code)->toBeNull()->and(pointsAccount($anna)->pending)->toBe(0)
        ->and(LoyaltyLot::query()->where('customer_id', $vera->id)->where('source', LoyaltyOperation::ReferralFriend->value)->whereNull('closed_at')->count())->toBe(0);
    expectSoundPoints($anna, $vera);
});

it('finds a broken invitation in the audit and the doctor (NF-152)', function (): void {
    referralOn();
    $anna = verifiedCustomer();
    $boris = verifiedCustomer();
    invite($anna, $boris);
    friendOrder($boris);
    $referral = referralOf($boris);
    expect(app(LoyaltyAudit::class)->all()['broken'])->toBe([]);

    DB::table('loyalty_referrals')->where('id', $referral->id)->update(['friend_points' => 301]);

    expect(app(LoyaltyAudit::class)->all()['broken'])->toBe(['referral '.$referral->id]);
    $this->artisan('shop:loyalty', ['--audit' => true])->assertFailed();
    $this->artisan('shop:doctor')->expectsOutputToContain('Приведи друга');
});

it('reads nothing while the function is off and was never used (NF-150, NF-151)', function (): void {
    pointsOn();
    $boris = verifiedCustomer();
    $order = buy($boris, cartWith(sellable()), 0);
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    completeOrder($order);
    returned($order->refresh(), [1]);
    $this->artisan('shop:loyalty')->assertSuccessful();
    app(CustomerAuthService::class)->markPhoneVerified($boris->refresh());

    expect(array_values(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'loyalty_referrals'))))->toBe([]);
});
