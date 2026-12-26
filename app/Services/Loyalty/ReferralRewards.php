<?php

declare(strict_types=1);

namespace App\Services\Loyalty;

use App\Enums\AuditAction;
use App\Enums\LoyaltyOperation;
use App\Enums\OrderStatus;
use App\Enums\ReferralReject;
use App\Enums\ReferralStatus;
use App\Enums\ReferralSuspicious;
use App\Enums\ReturnState;
use App\Enums\StockDocumentStatus;
use App\Exceptions\LoyaltyException;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\LoyaltyLot;
use App\Models\LoyaltyReferral;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Services\Returns\ReturnAmounts;
use App\Services\Users\AuditLogger;
use App\Settings\LoyaltySettings;
use App\Support\Money;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * LP-40…LP-43: the bonus of an invitation. Lock order (NF-152): request → invitation → points accounts by customer id.
 * Every change of an invitation happens under its row lock. Methods taking an invitation expect both locks held
 * ({@see lock()}) and run inside the caller's transaction.
 */
final class ReferralRewards
{
    /** Attempts after a deadlock or when the invitation changed under the locks. */
    private const ATTEMPTS = 3;

    /** Lot sources and journal kinds of the bonus. */
    private const KINDS = [LoyaltyOperation::ReferralFriend, LoyaltyOperation::ReferralReferrer];

    public function __construct(
        private readonly ReferralFeatures $features,
        private readonly LoyaltySettings $settings,
        private readonly LoyaltyLedger $ledger,
        private readonly ReferralChecks $checks,
        private readonly ReferralPhoneHash $hash,
        private readonly ReturnAmounts $amounts,
        private readonly AuditLogger $audit,
    ) {}

    /** Locks the invitation (by its primary key) and both accounts; null when it is gone. */
    public function lock(int $referralId): ?ReferralLock
    {
        $referral = LoyaltyReferral::query()->whereKey($referralId)->lockForUpdate()->first();

        if ($referral === null) {
            return null;
        }

        return new ReferralLock($referral, $this->ledger, $this->ledger->lockAccounts([$referral->referrer_id, $referral->friend_id]));
    }

    /**
     * Opens its own transaction and takes the locks in order: the order of the invitation, the invitation, the accounts
     * (D-345). Journal rows name the order, so it is never first touched after an account.
     *
     * @param  callable(ReferralLock, ?Order): void  $work
     *
     * @throws LoyaltyException when the invitation kept changing under the locks
     */
    public function transaction(int $referralId, callable $work): void
    {
        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            // Read before the transaction: on MySQL a plain read inside it would fix the snapshot before the locks are held.
            $orderId = LoyaltyReferral::query()->whereKey($referralId)->value('order_id');

            $done = DB::transaction(function () use ($referralId, $orderId, $work): bool {
                $order = $orderId === null ? null : Order::withTrashed()->whereKey($orderId)->lockForUpdate()->first();
                $lock = $this->lock($referralId);

                if ($lock === null) {
                    return true;
                }

                // The first order appeared meanwhile: start again with its lock.
                if ($lock->referral->order_id !== null && $lock->referral->order_id !== (int) $orderId) {
                    return false;
                }

                $work($lock, $order);
                $lock->save();

                return true;
            }, self::ATTEMPTS);

            if ($done) {
                return;
            }
        }

        throw new LoyaltyException(__('loyalty.referral.errors.changed'));
    }

    /**
     * LP-40: the friend's request became completed. Only the first one counts.
     *
     * @param  Collection<int, OrderItem>  $items
     */
    public function orderCompleted(ReferralLock $lock, Order $order, Collection $items): void
    {
        $referral = $lock->referral;

        if (! $this->isOpen($referral) || $referral->order_id !== null) {
            return;
        }

        $earlier = Order::withTrashed()->where('customer_id', $referral->friend_id)->where('id', '!=', $order->id)
            ->where('status', OrderStatus::Completed->value)->exists();

        // The first order was completed while the function did not work: no later one earns the bonus.
        if ($earlier) {
            $this->reject($referral, ReferralReject::Inactive);

            return;
        }

        $referral->order_id = $order->id;
        $this->evaluate($lock, $order, $items);

        if ($referral->isDirty()) {
            $referral->save();
        }
    }

    /** LP-40: a number was verified later: the invitations that wait for it. Each in a transaction of its own. */
    public function phoneVerified(Customer $customer): void
    {
        $ids = LoyaltyReferral::query()->where('status', ReferralStatus::Registered->value)->whereNotNull('order_id')
            ->where(fn ($query) => $query->where('friend_id', $customer->id)->orWhere('referrer_id', $customer->id))
            ->orderBy('id')->pluck('id');

        foreach ($ids as $id) {
            $this->settleWaiting((int) $id);
        }
    }

    /** A waiting invitation with a known order; a failure is reported and the hourly command tries again. */
    public function settleWaiting(int $referralId): void
    {
        try {
            $this->transaction($referralId, function (ReferralLock $lock, ?Order $order): void {
                if ($order !== null) {
                    $this->evaluate($lock, $order);
                }
            });
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Refuses, keeps waiting, sends to review or pays the bonus of an open invitation whose first order is known.
     *
     * @param  Collection<int, OrderItem>|null  $items  the positions of the order when they are loaded already
     */
    public function evaluate(ReferralLock $lock, Order $order, ?Collection $items = null): void
    {
        $referral = $lock->referral;

        if (! $this->isOpen($referral) || ! $this->features->enabled()) {
            return;
        }

        $friend = Customer::query()->find($referral->friend_id);
        $referrer = Customer::query()->find($referral->referrer_id);

        if ($friend === null || $referrer === null || $friend->is_blocked || $referrer->is_blocked
            || $friend->anonymized_at !== null || $referrer->anonymized_at !== null) {
            $this->reject($referral, ReferralReject::Blocked);

            return;
        }

        $registered = $referral->created_at ?? now();
        $deadline = $registered->copy()->addDays($this->settings->referral_order_days);

        if (($order->created_at ?? now())->greaterThan($deadline) || $order->customer_id !== $friend->id) {
            $this->reject($referral, ReferralReject::Expired);

            return;
        }

        $items ??= OrderItem::query()->where('order_id', $order->id)->orderBy('id')->get();
        $base = $this->base($order, $items);

        if ($base < $this->settings->referral_min_order * 100) {
            $this->reject($referral, ReferralReject::SmallOrder);

            return;
        }

        if ($this->returnedBelowMinimum($order, $items, $base)) {
            $this->reject($referral, ReferralReject::Returned);

            return;
        }

        if ($friend->phone_verified_at === null || $referrer->phone_verified_at === null) {
            // Waits for the phone, but not longer than the term of the first order.
            if (now()->greaterThan($deadline)) {
                $this->reject($referral, ReferralReject::Expired);
            } else {
                $referral->save();
            }

            return;
        }

        $reason = match (true) {
            $this->checks->samePhone($referrer, $friend) => ReferralReject::SelfInvite,
            $this->checks->phoneReused($friend, $referral->id) => ReferralReject::PhoneReused,
            $this->checks->existingCustomer($friend, $registered) => ReferralReject::ExistingCustomer,
            default => null,
        };

        if ($reason !== null) {
            $this->reject($referral, $reason);

            return;
        }

        // An invitation a staff member approved is not suspected again.
        if ($referral->decided_by_user_id === null) {
            if ($this->suspect($referral, $this->checks->flags($referrer, $friend, $order))) {
                return;
            }

            if ($referral->status === ReferralStatus::Review) {
                $referral->save();

                return;
            }
        }

        $this->award($lock, $order, $referrer, $friend, $base);
    }

    /**
     * LP-41: applies the setting «Подозрительные приглашения» to the signs found.
     *
     * @param  list<string>  $flags
     * @return bool whether the invitation stops here
     */
    public function suspect(LoyaltyReferral $referral, array $flags): bool
    {
        if ($flags === [] || $this->settings->referral_suspicious === ReferralSuspicious::Ignore) {
            return false;
        }

        $referral->review_flags = implode(',', array_values(array_unique([...self::flagList($referral), ...$flags])));

        if ($this->settings->referral_suspicious === ReferralSuspicious::Reject) {
            $this->reject($referral, ReferralReject::Suspicious);

            return true;
        }

        $referral->status = ReferralStatus::Review;
        $referral->save();

        return true;
    }

    public function reject(LoyaltyReferral $referral, ReferralReject $reason, ?int $userId = null): void
    {
        $referral->status = ReferralStatus::Rejected;
        $referral->reject_reason = $reason;
        $referral->decided_by_user_id = $userId ?? $referral->decided_by_user_id;
        $referral->save();
    }

    /**
     * Takes back the waiting lots of both sides; false (and nothing changed) when one of them is available already.
     *
     * @param  int|null  $skip  a customer whose account is emptied by the caller
     */
    public function cancelWaiting(LoyaltyReferral $referral, ?int $returnId = null, ?int $userId = null, ?int $skip = null): bool
    {
        if ($referral->order_id === null) {
            return true;
        }

        $ids = array_values(array_diff([$referral->referrer_id, $referral->friend_id], [$skip]));
        sort($ids);
        $found = [];
        $available = false;

        foreach ($ids as $customerId) {
            $book = $this->ledger->open($customerId);

            if ($book === null) {
                continue;
            }

            $lots = $book->lots->filter(fn (LoyaltyLot $lot): bool => $lot->order_id === $referral->order_id && in_array($lot->source, self::KINDS, true));
            $available = $available || $lots->contains(fn (LoyaltyLot $lot): bool => $lot->activated_at !== null);
            $found[] = [$book, $lots];
        }

        foreach ($found as [$book, $lots]) {
            if (! $available) {
                foreach ($lots as $lot) {
                    $this->ledger->cancelWaiting($book, $lot, $returnId, $userId);
                }
            }

            $this->ledger->save($book);
        }

        return ! $available;
    }

    /**
     * LP-42: before the points of a return are posted; null (and no query) while there was never an invitation.
     */
    public function lockForReturn(Order $order): ?LoyaltyReferral
    {
        if (! $this->features->used() || $order->customer_id === null) {
            return null;
        }

        return $this->lockByOrder($order, fn ($query) => $query->where('status', ReferralStatus::Qualified->value));
    }

    /** LP-42: a return inside the waiting time cancels the bonus. */
    public function returnPosted(LoyaltyReferral $referral, Order $order, int $returnId, int $userId): void
    {
        $items = OrderItem::query()->where('order_id', $order->id)->orderBy('id')->get();
        // The basis the bonus was paid for is kept in the journal; the order changes with every return.
        $base = DB::table('loyalty_transactions')->where('order_id', $order->id)
            ->whereIn('kind', array_map(fn (LoyaltyOperation $kind): string => $kind->value, self::KINDS))
            ->orderBy('id')->value('base');

        if ($base === null || ! $this->returnedBelowMinimum($order, $items, Money::fromRubles((string) $base))) {
            return;
        }

        if ($this->cancelWaiting($referral, $returnId, $userId)) {
            $this->reject($referral, ReferralReject::Returned);
        }
    }

    /**
     * LP-42: before the points of a cancelled return are taken again; null (and no query) while the setting is off or
     * there was never an invitation.
     */
    public function lockForReturnCancel(Order $order): ?LoyaltyReferral
    {
        // Fail closed: nothing is paid again while the function or points do not work (LP-36).
        if (! $this->settings->referral_restore_on_return_cancel || ! $this->features->used() || $order->customer_id === null || ! $this->features->enabled()) {
            return null;
        }

        return $this->lockByOrder($order, fn ($query) => $query->where('status', ReferralStatus::Rejected->value)
            ->where('reject_reason', ReferralReject::Returned->value));
    }

    /**
     * LP-42: the cancelled return no longer keeps the order below the minimum: the bonus lots a return had cancelled are
     * made again. Once: only a refused invitation gets here and it stops being one. Expects {@see lockForReturnCancel()}.
     */
    public function returnCancelled(LoyaltyReferral $referral, Order $order, int $returnId, User $actor): void
    {
        $friend = Customer::query()->find($referral->friend_id);
        $referrer = Customer::query()->find($referral->referrer_id);

        if ($friend === null || $referrer === null || ! LoyaltyFeatures::mayTakePart($friend) || ! LoyaltyFeatures::mayTakePart($referrer)) {
            return;
        }

        $sides = [
            $friend->id => [LoyaltyOperation::ReferralFriend, $referral->friend_points],
            $referrer->id => [LoyaltyOperation::ReferralReferrer, $referral->referrer_points],
        ];
        ksort($sides);
        $cancelled = [];
        $base = null;

        // The lots a return took back and what of the snapshot is not held any more.
        foreach ($sides as $customerId => [$kind, $points]) {
            $rows = DB::table('loyalty_transactions as t')->join('loyalty_lots as l', 'l.id', '=', 't.lot_id')
                ->where('t.customer_id', $customerId)->where('t.order_id', $order->id)->where('l.source', $kind->value)
                ->orderBy('t.id')->get(['t.kind', 't.points', 't.base', 't.order_return_id', 't.lot_id']);
            $byReturn = $rows->last(fn (object $row): bool => $row->kind === LoyaltyOperation::Revoke->value && $row->order_return_id !== null);
            $missing = $points - (int) $rows->sum('points');

            if ($byReturn !== null && $missing > 0) {
                $cancelled[$customerId] = [(int) $byReturn->lot_id, $missing];
                $base ??= (int) Money::fromRubles((string) $rows->first(fn (object $row): bool => $row->base !== null)?->base);
            }
        }

        if ($cancelled === []) {
            return;
        }

        $items = OrderItem::query()->where('order_id', $order->id)->orderBy('id')->get();

        if ($this->returnedBelowMinimum($order, $items, (int) $base)) {
            return;
        }

        $restored = [];
        $waiting = false;
        $limited = false;

        foreach ($cancelled as $customerId => [$lotId, $points]) {
            $original = LoyaltyLot::query()->findOrFail($lotId);

            // Another friend may have taken the free place of the limit meanwhile.
            if ($customerId === $referrer->id && $this->overLimit($referrer->id, $original->created_at)) {
                $limited = true;

                continue;
            }

            $book = $this->ledger->open($customerId, create: true);
            assert($book !== null);
            $this->ledger->reaward($book, $original, $points, (int) $base, $returnId, $actor->id);
            $this->ledger->save($book);
            $restored[] = $points;
            $waiting = $waiting || $original->available_at->greaterThan(now());
        }

        $referral->forceFill([
            'status' => $waiting ? ReferralStatus::Qualified : ReferralStatus::Rewarded,
            'reject_reason' => $limited ? ReferralReject::Limit : null,
            'referrer_points' => $limited ? 0 : $referral->referrer_points,
            'rewarded_at' => $waiting ? null : ($referral->rewarded_at ?? now()),
        ])->save();
        $this->audit->record(AuditAction::ReferralBonusRestored, $actor, $referral, ['referral' => $referral->id, 'points' => array_sum($restored)]);
    }

    /**
     * The invitation of an order the caller holds the lock of. It is found by a plain read (every writer of `order_id`
     * holds that lock) and locked by its primary key: a locking read over `order_id` would lock a gap of the index and
     * deadlock with the completion of another order, which writes `order_id` after the accounts.
     *
     * @param  Closure(Builder<LoyaltyReferral>): mixed  $state
     */
    private function lockByOrder(Order $order, Closure $state): ?LoyaltyReferral
    {
        $query = LoyaltyReferral::query()->where('order_id', $order->id);
        $state($query);
        $id = $query->value('id');

        if ($id === null) {
            return null;
        }

        // Checked again under the lock: the status may have moved.
        $locked = LoyaltyReferral::query()->whereKey($id);
        $state($locked);
        $referral = $locked->lockForUpdate()->first();

        if ($referral === null || $referral->order_id !== $order->id) {
            return null;
        }

        $this->ledger->lockAccounts([$referral->referrer_id, $referral->friend_id]);

        return $referral;
    }

    /**
     * LP-05: the basis of the order as for points, on the certificate amount it had when it was completed.
     *
     * @param  iterable<OrderItem>  $items
     */
    private function base(Order $order, iterable $items): int
    {
        $base = array_sum($this->amounts->nets($order, $items));

        if ($this->settings->points_accrue_on_certificate) {
            return $base;
        }

        // Only an order paid with a certificate has returns that moved money back to it.
        $refunded = $order->gift_certificate_id === null ? 0 : $this->kopecks(DB::table('order_returns')
            ->where('order_id', $order->id)->where('status', StockDocumentStatus::Posted->value)->pluck('certificate_refund'));

        return LoyaltyCalculator::certificateBase($base, Money::fromRubles((string) $order->total), Money::fromRubles($order->certificate_amount ?? '0') + $refunded);
    }

    /**
     * The order is returned completely, or «basis less the returned share of the positions» fell below the minimum.
     *
     * @param  iterable<OrderItem>  $items
     */
    private function returnedBelowMinimum(Order $order, iterable $items, int $base): bool
    {
        if ($order->return_state === ReturnState::Full) {
            return true;
        }

        if ($order->return_state === ReturnState::None) {
            return false;
        }

        $total = array_sum($this->amounts->nets($order, $items));
        $returned = $this->kopecks(DB::table('order_return_items as i')
            ->join('order_returns as r', 'r.id', '=', 'i.return_id')
            ->where('r.order_id', $order->id)->where('r.status', StockDocumentStatus::Posted->value)->pluck('i.calc_amount'));

        if ($total <= 0) {
            return false;
        }

        $left = (int) bcdiv(bcmul((string) $base, (string) max(0, $total - $returned)), (string) $total, 0);

        return $left < $this->settings->referral_min_order * 100;
    }

    private function award(ReferralLock $lock, Order $order, Customer $referrer, Customer $friend, int $base): void
    {
        $referral = $lock->referral;
        $groups = CustomerGroup::query()->whereKey([$friend->customer_group_id, $referrer->customer_group_id])->get()->keyBy('id');
        // LP-06: a group with the multiplier 0 receives nothing.
        $takes = fn (Customer $customer): bool => LoyaltyFeatures::multiplier($groups->get($customer->customer_group_id)) > 0;
        $friendPoints = $takes($friend) ? max(0, $this->settings->referral_friend_points) : 0;
        $referrerPoints = $takes($referrer) ? max(0, $this->settings->referral_referrer_points) : 0;
        $sides = [$friend->id => [$friendPoints, LoyaltyOperation::ReferralFriend], $referrer->id => [$referrerPoints, LoyaltyOperation::ReferralReferrer]];
        ksort($sides);

        // The limit is counted under the referrer's account lock.
        if ($referrerPoints > 0 && $lock->book($referrer->id, create: true) !== null && $this->overLimit($referrer->id)) {
            $referrerPoints = 0;
            $sides[$referrer->id][0] = 0;
            $referral->reject_reason = ReferralReject::Limit;
        }

        foreach ($sides as $customerId => [$points, $kind]) {
            if ($points === 0) {
                continue;
            }

            $book = $lock->book($customerId, create: true);
            assert($book !== null);
            $this->ledger->award($book, $order->id, $points, $base, $kind);
        }

        $now = now();
        $instant = $this->settings->points_hold_days === 0;
        $referral->forceFill([
            'status' => $instant ? ReferralStatus::Rewarded : ReferralStatus::Qualified,
            'order_id' => $order->id,
            'friend_points' => $friendPoints,
            'referrer_points' => $referrerPoints,
            'friend_phone_hash' => $this->hash->make((string) $friend->phone),
            'qualified_at' => $now,
            'rewarded_at' => $instant ? $now : null,
        ])->save();
    }

    /**
     * @param  \Illuminate\Support\Collection<int, mixed>  $amounts  decimal values of one column
     */
    private function kopecks(\Illuminate\Support\Collection $amounts): int
    {
        return (int) $amounts->sum(fn (mixed $amount): int => Money::fromRubles($amount));
    }

    /**
     * LP-43: bonuses of the referrer in the calendar month (of `$at`, now by default) and ever, counted from the lots
     * under the account lock (lots change only under it); a cancelled lot does not count.
     */
    private function overLimit(int $referrerId, ?CarbonInterface $at = null): bool
    {
        $monthly = $this->settings->referral_monthly_limit;
        $total = $this->settings->referral_total_limit;

        if ($monthly <= 0 && $total <= 0) {
            return false;
        }

        $lots = DB::table('loyalty_lots')->where('customer_id', $referrerId)->where('source', LoyaltyOperation::ReferralReferrer->value)
            ->where(fn ($query) => $query->whereNull('closed_at')->orWhereNotNull('activated_at'))
            ->lockForUpdate()->pluck('created_at');
        $month = ($at ?? now())->format('Y-m');

        return ($total > 0 && $lots->count() >= $total)
            || ($monthly > 0 && $lots->filter(fn (mixed $created): bool => str_starts_with((string) $created, $month))->count() >= $monthly);
    }

    private function isOpen(LoyaltyReferral $referral): bool
    {
        return in_array($referral->status, [ReferralStatus::Registered, ReferralStatus::Review], true);
    }

    /**
     * @return list<string>
     */
    public static function flagList(LoyaltyReferral $referral): array
    {
        return $referral->review_flags === null || $referral->review_flags === '' ? [] : explode(',', $referral->review_flags);
    }
}
