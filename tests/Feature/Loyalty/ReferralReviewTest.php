<?php

declare(strict_types=1);

use App\Enums\ReferralReject;
use App\Enums\ReferralStatus;
use App\Filament\Resources\Referrals\Pages\ListReferrals;
use App\Filament\Resources\Referrals\ReferralResource;
use App\Models\Customer;
use App\Models\LoyaltyAccount;
use App\Models\LoyaltyReferral;
use App\Models\LoyaltyTransaction;
use App\Models\User;
use App\Services\Certificates\CertificateAudit;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Customers\CustomerAuthService;
use App\Services\Loyalty\LoyaltyAudit;
use App\Services\Loyalty\ReferralAttribution;
use App\Services\Returns\ReturnService;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

/** Measured totals of D-358: all queries a bonus adds to a completion. */
const WARM_TOTAL = 18;

const COLD_POINTS = 6;

const COLD_TOTAL = 16;

/** The review of PR #106: R1, R3, R4, R5, R7, R8 and the round 2 findings N1 and N3. */
beforeEach(function (): void {
    Mail::fake();
    sales(['min_order_amount' => 0]);
    returnsOn();
});

function referralFor(Customer $friend): LoyaltyReferral
{
    return LoyaltyReferral::query()->where('friend_id', $friend->id)->firstOrFail();
}

/** @return list<string> the SQL of every query of `$work` */
function referralQueries(Closure $work): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $work();
    DB::disableQueryLog();

    return array_column(DB::getQueryLog(), 'query');
}

it('opens the list with paid invitations for the administrator and the manager (R1, LP-45)', function (string $role): void {
    referralOn();
    $anna = verifiedCustomer();
    $boris = verifiedCustomer();
    $vera = verifiedCustomer();
    invite($anna, $boris);
    $rewarded = friendOrder($boris);
    $this->travel(15)->days();
    $this->artisan('shop:loyalty')->assertSuccessful();
    invite($anna, $vera);
    $qualified = friendOrder($vera);
    expect(referralFor($boris)->status)->toBe(ReferralStatus::Rewarded)->and(referralFor($vera)->status)->toBe(ReferralStatus::Qualified);

    // The guard is named: the buyer of the orders above made «customer» the default one.
    $this->actingAs($role === 'admin' ? User::factory()->admin()->create() : User::factory()->manager()->create(), 'web');

    $this->get(ReferralResource::getUrl('index'))->assertOk()->assertSee($rewarded->number)->assertSee($qualified->number)->assertSee($qualified->uuid);
    Livewire::test(ListReferrals::class)->assertCanSeeTableRecords(LoyaltyReferral::query()->get());
})->with(['admin', 'manager']);

it('asks no query per row in the list (NF-151)', function (): void {
    referralOn(['referral_monthly_limit' => 0]);
    $anna = verifiedCustomer();
    $pay = function () use ($anna): void {
        $friend = verifiedCustomer();
        invite($anna, $friend);
        friendOrder($friend);
    };
    $pay();
    $admin = User::factory()->admin()->create();
    $list = function () use ($admin): int {
        $this->actingAs($admin, 'web');

        return count(referralQueries(fn () => Livewire::test(ListReferrals::class)->assertOk()));
    };
    $list();
    $one = $list();
    $pay();
    $pay();

    expect($list())->toBe($one);
});

/**
 * The queries of a completion without an invitation and of one with a bonus: all of them and those of the points tables.
 *
 * @return array{plain: array{0: int, 1: int}, bonus: array{0: int, 1: int}}
 */
function bonusBudget(bool $warm): array
{
    referralOn();
    $admin = returnAdmin();
    $anna = verifiedCustomer();
    $plain = verifiedCustomer();
    $friend = verifiedCustomer();

    // Warm: every side has an account with an open lot. Cold: nobody ever had points.
    if ($warm) {
        foreach ([$anna, $plain, $friend] as $customer) {
            givePoints($customer, 10);
        }
    }

    invite($anna, $friend);
    $order = fn (Customer $buyer) => buy($buyer, cartWith(sellable(['base_price' => '1500.00'])), 0, ['email' => $buyer->email, 'phone' => (string) $buyer->phone]);
    $first = $order($plain);
    $second = $order($friend);
    // NF-151 counts the read of the positions apart: it only asks whether the account exists.
    $count = fn (array $queries): array => [count($queries), count(array_filter($queries, fn (string $sql): bool => preg_match('/loyalty_(accounts|lots|transactions)/', $sql) === 1
        && preg_match('/from .order_items./', $sql) !== 1))];
    // The first completion of the run warms the caches of the process.
    completeOrder($order(verifiedCustomer()), $admin);

    $result = ['plain' => $count(referralQueries(fn () => completeOrder($first, $admin))), 'bonus' => $count(referralQueries(fn () => completeOrder($second, $admin)))];
    expect(referralFor($friend)->status)->toBe(ReferralStatus::Qualified);
    expectSoundPoints($anna, $plain, $friend);

    return $result;
}

it('adds eight points queries to a completion for the bonus with existing accounts (NF-151)', function (): void {
    ['plain' => $plain, 'bonus' => $bonus] = bonusBudget(warm: true);

    // D-358: the points tables, then everything (the invitation and the checks of LP-41 included).
    expect($bonus[1] - $plain[1])->toBe(8)->and($bonus[0] - $plain[0])->toBe(WARM_TOTAL);
});

it('keeps the bonus within its budget when nobody had points yet (NF-151)', function (): void {
    ['plain' => $plain, 'bonus' => $bonus] = bonusBudget(warm: false);

    expect($bonus[1] - $plain[1])->toBe(COLD_POINTS)->and($bonus[0] - $plain[0])->toBe(COLD_TOTAL);
});

it('makes the accounts of both sides with an open invitation only (NF-152)', function (): void {
    referralOn();
    $anna = verifiedCustomer();
    $boris = verifiedCustomer();
    invite($anna, $boris);

    expect(LoyaltyAccount::query()->whereIn('customer_id', [$anna->id, $boris->id])->count())->toBe(2);

    $refused = verifiedCustomer(['phone' => $anna->phone]);
    invite($other = verifiedCustomer(['phone' => $anna->phone]), $refused);

    expect(referralFor($refused)->status)->toBe(ReferralStatus::Rejected)
        ->and(LoyaltyAccount::query()->whereIn('customer_id', [$other->id, $refused->id])->exists())->toBeFalse();
});

it('starts the erasure again when a bonus was paid after it read the orders (review of PR #106, N3)', function (): void {
    referralOn();
    $anna = verifiedCustomer();
    $boris = verifiedCustomer();
    invite($anna, $boris);
    $order = buy($boris, cartWith(sellable(['base_price' => '1500.00'])), 0, ['email' => $boris->email, 'phone' => (string) $boris->phone]);
    $done = false;
    DB::listen(function ($query) use (&$done, $boris, $order): void {
        // Right after the plain read of the orders to lock, the invitation is paid.
        if (! $done && preg_match('/^select .order_id. from .loyalty_referrals./', $query->sql) === 1) {
            $done = true;
            LoyaltyReferral::query()->where('friend_id', $boris->id)->update(['status' => ReferralStatus::Qualified->value, 'order_id' => $order->id]);
        }
    });

    // Inside the transaction of the test the retryable error reaches the caller; on its own the anonymizer retries it.
    expect(fn () => app(CustomerAnonymizer::class)->anonymize($anna->refresh()))->toThrow(DeadlockException::class)
        ->and($done)->toBeTrue()
        ->and($anna->refresh()->anonymized_at)->toBeNull();

    app(CustomerAnonymizer::class)->anonymize($anna);
    expect($anna->refresh()->anonymized_at)->not->toBeNull()->and(referralFor($boris)->status)->toBe(ReferralStatus::Rejected);
});

it('keeps the verified phone when the invitation step fails, and pays it later (R3)', function (): void {
    referralOn();
    $anna = verifiedCustomer();
    $boris = verifiedCustomer(['phone_verified_at' => null]);
    invite($anna, $boris);
    friendOrder($boris);
    Exceptions::fake();
    $broken = true;
    DB::listen(function ($query) use (&$broken): void {
        if ($broken && str_contains($query->sql, 'loyalty_referrals') && str_contains($query->sql, 'order_id')) {
            throw new RuntimeException('deadlock');
        }
    });

    // As the phone screen does: inside its own transaction with the customer row locked.
    DB::transaction(function () use ($boris): void {
        app(CustomerAuthService::class)->markPhoneVerified(Customer::query()->whereKey($boris->id)->lockForUpdate()->firstOrFail());
    });
    $broken = false;

    Exceptions::assertReported(RuntimeException::class);
    expect($boris->refresh()->phone_verified_at)->not->toBeNull()->and(referralFor($boris)->status)->toBe(ReferralStatus::Registered);

    $this->artisan('shop:loyalty')->assertSuccessful();
    expect(referralFor($boris)->status)->toBe(ReferralStatus::Qualified);
});

it('never makes a referred friend of an account registered before the link (LP-39)', function (): void {
    referralOn();
    $anna = verifiedCustomer(['referral_code' => 'ABCDEFGH']);
    verifiedCustomer(['email' => 'old@example.com']);
    $mark = $this->get('/r/'.$anna->referral_code)->getCookie(ReferralAttribution::COOKIE)->getValue();

    $this->withCookie(ReferralAttribution::COOKIE, $mark)->post(route('customer.register.store'), registrationBody(['email' => 'old@example.com']))
        ->assertRedirect(route('customer.confirm'));
    // No code is sent for a confirmed account, so there is nothing to confirm.
    $this->withCookie(ReferralAttribution::COOKIE, $mark)->post(route('customer.confirm.store'), ['email' => 'old@example.com', 'code' => '000000']);

    expect(LoyaltyReferral::query()->count())->toBe(0);
});

it('closes an invitation whose first order was completed while the function did not work (R7)', function (): void {
    referralOn();
    $anna = verifiedCustomer();
    $boris = verifiedCustomer();
    $vera = verifiedCustomer();
    invite($anna, $boris);
    invite($anna, $vera);
    pointsOn(['referral_enabled' => false]);
    friendOrder($boris);
    friendOrder($vera);
    pointsOn(['referral_enabled' => true]);

    signInCustomer($this, $boris);
    nextRequest();
    $this->get(route('customer.bonuses'))->assertOk()->assertSee(__('loyalty.referral.friend_rejected'))->assertDontSee('Вас пригласили');

    // The next completion and the hourly step close them.
    friendOrder($boris);
    expect(referralFor($boris)->reject_reason)->toBe(ReferralReject::Inactive);
    $this->artisan('shop:loyalty')->assertSuccessful();
    expect(referralFor($vera)->reject_reason)->toBe(ReferralReject::Inactive);
});

it('leaves only the accounts made at binding when no bonus follows (R7)', function (): void {
    referralOn();
    $anna = verifiedCustomer();
    $small = verifiedCustomer();
    $waiting = verifiedCustomer(['phone_verified_at' => null]);
    invite($anna, $small);
    invite($anna, $waiting);
    friendOrder($small, '900.00');
    friendOrder($waiting);

    expect(referralFor($small)->reject_reason)->toBe(ReferralReject::SmallOrder)
        // The accounts made at binding stay empty: no bonus was paid.
        ->and(pointsAccount($anna)->earned_total)->toBe(0)
        ->and(LoyaltyTransaction::query()->where('customer_id', $anna->id)->exists())->toBeFalse();
    expectSoundPoints($anna, $small, $waiting);
});

it('gives no bonus back while the function or points do not work (R5)', function (string $off): void {
    referralOn(['referral_restore_on_return_cancel' => true]);
    $admin = returnAdmin();
    $anna = verifiedCustomer();
    $boris = verifiedCustomer();
    invite($anna, $boris);
    $return = returned(friendOrder($boris), [1], [], $admin);
    pointsOn($off === 'points' ? ['points_enabled' => false] : ['referral_enabled' => false]);

    app(ReturnService::class)->cancel($return->id, 'Ошибка', $return->refresh()->version, $admin);

    expect(referralFor($boris)->status)->toBe(ReferralStatus::Rejected)->and(pointsAccount($anna)->pending)->toBe(0);
})->with(['points', 'referral']);

it('checks the limit again when a bonus comes back (LP-42, LP-43)', function (): void {
    referralOn(['referral_restore_on_return_cancel' => true, 'referral_monthly_limit' => 1]);
    $this->travelTo(now()->startOfMonth()->addDay());
    $admin = returnAdmin();
    $anna = verifiedCustomer();
    $boris = verifiedCustomer();
    $vera = verifiedCustomer();
    invite($anna, $boris);
    $return = returned(friendOrder($boris), [1], [], $admin);
    invite($anna, $vera);
    friendOrder($vera);

    app(ReturnService::class)->cancel($return->id, 'Ошибка', $return->refresh()->version, $admin);

    $referral = referralFor($boris);
    expect($referral->status)->toBe(ReferralStatus::Qualified)->and($referral->referrer_points)->toBe(0)
        ->and($referral->reject_reason)->toBe(ReferralReject::Limit)->and(pointsAccount($anna)->pending)->toBe(300)
        ->and(pointsAccount($boris)->pending)->toBe(375);
    expectSoundPoints($anna, $boris, $vera);
});

it('makes the lots available at once when the waiting time is over at the restore (LP-42)', function (): void {
    referralOn(['referral_restore_on_return_cancel' => true]);
    $admin = returnAdmin();
    $anna = verifiedCustomer();
    $boris = verifiedCustomer();
    invite($anna, $boris);
    $return = returned(friendOrder($boris), [1], [], $admin);
    $this->travel(20)->days();

    app(ReturnService::class)->cancel($return->id, 'Ошибка', $return->refresh()->version, $admin);

    expect(referralFor($boris)->status)->toBe(ReferralStatus::Rewarded)->and(referralFor($boris)->rewarded_at)->not->toBeNull()
        ->and(pointsAccount($anna)->balance)->toBe(300)->and(pointsAccount($anna)->pending)->toBe(0);
    expectSoundPoints($anna, $boris);
});

it('finds the order whose total does not follow the formula with points (LP-16, NF-152)', function (): void {
    pointsOn();
    $customer = verifiedCustomer();
    givePoints($customer, 100);
    $order = buy($customer, cartWith(sellable(['base_price' => '1000.00'])), 100);
    $audit = app(LoyaltyAudit::class);
    expect($audit->brokenOrders([$order->id]))->toBe([]);

    DB::table('orders')->where('id', $order->id)->update(['total' => '901.00']);

    expect($audit->brokenOrders([$order->id]))->toBe(['order '.$order->number]);
});

it('finds a certificate amount above what the order costs and returns that disagree with the journal (GC-15, NF-152)', function (): void {
    certificatesOn();
    $admin = returnAdmin();
    $customer = verifiedCustomer();
    $audit = app(CertificateAudit::class);
    $buyWith = function () use ($customer, $admin) {
        $cart = cartWith(sellable(['base_price' => '1000.00']));
        $cart->forceFill(['gift_certificate_id' => issueCertificate(['amount' => 500000], $admin)->id])->save();

        return completeOrder(buy($customer, $cart, 0), $admin);
    };

    $above = $buyWith();
    expect($audit->brokenOrders([$above->id]))->toBe([]);
    // The journal still agrees; only the bound of GC-15 does not hold.
    DB::table('orders')->where('id', $above->id)->update(['total' => '100.00']);
    expect($audit->brokenOrders([$above->id]))->toBe([$above->number]);

    $returnedOrder = $buyWith();
    $return = returned($returnedOrder, [1], [], $admin);
    expect($audit->brokenOrders([$returnedOrder->id]))->toBe([]);
    DB::table('order_returns')->where('id', $return->id)->update(['certificate_refund' => '999.00']);
    expect($audit->brokenOrders([$returnedOrder->id]))->toBe([$returnedOrder->number]);
});
