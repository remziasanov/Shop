<?php

declare(strict_types=1);

namespace App\Services\Loyalty;

use App\Enums\LoyaltyOperation;
use App\Exceptions\LoyaltyException;
use App\Models\LoyaltyAccount;
use App\Models\LoyaltyLot;
use App\Models\LoyaltyTransaction;
use App\Models\Order;
use App\Settings\LoyaltySettings;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of points accounts, lots and journal rows (LP-02, NF-152, D-345): {@see open()} locks the account row
 * (and reads its lots), the operations change the book and write journal rows, {@see save()} writes the lots and the
 * account. `balance + pending − debt` always equals the sum of the journal. Every method runs inside the caller's
 * transaction; the account is the last thing it locks (request → products → variants → number → promo code →
 * certificate → accounts by customer id).
 */
final class LoyaltyLedger
{
    public function __construct(
        private readonly LoyaltyFeatures $features,
        private readonly LoyaltySettings $settings,
        private readonly LoyaltyNotices $notices,
    ) {}

    /**
     * Locks the account and brings it in order (LP-08). Null when there is none and `$create` is false.
     *
     * @param  list<int>  $also  ids of lots to read beside the open ones (closed lots that may be revived)
     */
    public function open(int $customerId, bool $create = false, array $also = []): ?LoyaltyBook
    {
        $account = $this->lockAccount($customerId);

        if ($account === null) {
            if (! $create) {
                return null;
            }

            $now = now();
            DB::table('loyalty_accounts')->insertOrIgnore(['customer_id' => $customerId, 'created_at' => $now, 'updated_at' => $now]);
            $account = $this->lockAccount($customerId) ?? throw new LoyaltyException(__('loyalty.errors.changed'));
        }

        return $this->openLocked($account, $also);
    }

    /**
     * {@see open()} of an account the caller has locked already ({@see lockAccounts()}).
     *
     * @param  list<int>  $also
     */
    public function openLocked(LoyaltyAccount $account, array $also = []): LoyaltyBook
    {
        $customerId = $account->customer_id;

        // An account with nothing in it has no open lot (LP-02); a locking read is a current one on MySQL.
        $lots = $account->balance + $account->pending === 0 && $also === []
            ? new Collection
            : LoyaltyLot::query()->where('customer_id', $customerId)
                ->where(fn ($query) => $query->whereNull('closed_at')->when($also !== [], fn ($query) => $query->orWhereIn('id', $also)))
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

        $book = new LoyaltyBook($account, $lots);
        $this->settle($book);

        return $book;
    }

    /**
     * LP-08, LP-25: lapsed lots burn, waiting ones whose time came become available (a debt is taken from them first).
     * Nothing while the switch is off: the terms do not run against the customer then (LP-01).
     */
    public function settle(LoyaltyBook $book): void
    {
        if (! $this->features->enabled()) {
            return;
        }

        $now = now();

        foreach ($book->lots as $lot) {
            if ($lot->closed_at === null && $lot->activated_at !== null && $lot->expires_at !== null && $lot->expires_at->lessThan($now)) {
                $this->burn($book, $lot, $now);
            }
        }

        foreach ($book->lots->sortBy(fn (LoyaltyLot $lot): string => $lot->available_at->format('Y-m-d H:i:s').sprintf('%020d', $lot->id)) as $lot) {
            if ($lot->closed_at !== null || $lot->activated_at !== null || $lot->available_at->greaterThan($now)) {
                continue;
            }

            // Lapsed before anybody looked: it burns, the debt is not taken from it.
            if ($lot->expires_at !== null && $lot->expires_at->lessThan($now)) {
                $this->burn($book, $lot, $now);

                continue;
            }

            $amount = $lot->remaining;
            $debt = min($book->account->debt, $amount);
            $book->account->pending = max(0, $book->account->pending - $amount);
            $book->account->balance += $amount - $debt;
            $book->account->debt -= $debt;
            $lot->activated_at = $now;
            $this->reduce($lot, $debt, $now);
            $book->activated += $amount - $debt;
        }
    }

    /** Writes the changed lots and the account, then tells the customer what happened to the lots. */
    public function save(LoyaltyBook $book): void
    {
        foreach ($book->lots as $lot) {
            if ($lot->isDirty()) {
                $lot->save();
            }
        }

        if ($book->account->isDirty()) {
            $book->account->save();
        }

        $this->notices->lots($book->account->customer_id, $book->activated, $book->burned);
        $book->activated = 0;
        $book->burned = 0;
    }

    /**
     * LP-04, LP-07: a new lot of an order.
     */
    public function accrue(LoyaltyBook $book, int $orderId, int $points, int $base, string $percent, string $multiplier): LoyaltyLot
    {
        $now = now();
        $available = $now->copy()->addDays($this->settings->points_hold_days);
        $expires = $this->settings->points_expiry_days > 0 ? $available->copy()->addDays($this->settings->points_expiry_days)->endOfDay()->startOfSecond() : null;
        $lot = $this->addLot($book, $orderId, LoyaltyOperation::Accrual, $points, $available, $expires, $this->settings->points_hold_days === 0);
        $book->account->earned_total += $points;
        $this->write($book, LoyaltyOperation::Accrual, $points, ['order_id' => $orderId, 'lot_id' => $lot->id, 'base' => $base, 'percent' => $percent, 'multiplier' => $multiplier]);
        $this->features->markUsed();

        return $lot;
    }

    /**
     * NF-152: makes missing accounts, in the order of the customer ids, without reading them first. A locking read of a
     * missing account locks a gap of the index, and two transactions that hold such a gap deadlock on their inserts:
     * so the accounts of an invitation are made at registration (LP-39, each in a short transaction of its own), and a
     * first accrual makes its account before it locks it.
     *
     * @param  list<int>  $customerIds
     */
    public function ensureAccounts(array $customerIds): void
    {
        sort($customerIds);

        foreach ($customerIds as $customerId) {
            $now = now();
            DB::table('loyalty_accounts')->insertOrIgnore(['customer_id' => $customerId, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    /**
     * LP-42, NF-152: locks the accounts of several customers in the order of the customer ids, before anything is done
     * with any of them. No account is made here (those of an open invitation exist since {@see ensureAccounts()}).
     *
     * @param  list<int>  $customerIds
     * @return array<int, LoyaltyAccount> by customer id
     */
    public function lockAccounts(array $customerIds): array
    {
        sort($customerIds);
        $accounts = [];

        foreach (array_unique($customerIds) as $customerId) {
            $account = $this->lockAccount($customerId);

            if ($account !== null) {
                $accounts[$customerId] = $account;
            }
        }

        return $accounts;
    }

    /** LP-42: a waiting lot of the bonus for a friend; `$base` is the basis of the order in kopecks. */
    public function award(LoyaltyBook $book, int $orderId, int $points, int $base, LoyaltyOperation $kind): void
    {
        $now = now();
        $available = $now->copy()->addDays($this->settings->points_hold_days);
        $expires = $this->settings->points_expiry_days > 0 ? $available->copy()->addDays($this->settings->points_expiry_days)->endOfDay()->startOfSecond() : null;
        $lot = $this->addLot($book, $orderId, $kind, $points, $available, $expires, $this->settings->points_hold_days === 0);
        $book->account->earned_total += $points;
        $this->write($book, $kind, $points, ['order_id' => $orderId, 'lot_id' => $lot->id, 'base' => $base]);
        $this->features->markUsed();
    }

    /**
     * LP-42: gives a cancelled bonus back with the terms of the lot it had: what was left of the waiting time, the same
     * expiry and the same day of award (the limits of LP-43 count by it).
     */
    public function reaward(LoyaltyBook $book, LoyaltyLot $original, int $points, int $base, int $returnId, int $userId): void
    {
        $lot = $this->addLot($book, (int) $original->order_id, $original->source, $points, $original->available_at, $original->expires_at, $original->available_at->lessThanOrEqualTo(now()));
        $lot->setAttribute('created_at', $original->created_at);
        $book->account->earned_total += $points;
        $this->write($book, $original->source, $points, ['order_id' => $lot->order_id, 'order_return_id' => $returnId, 'lot_id' => $lot->id, 'base' => $base, 'user_id' => $userId]);
        $this->features->markUsed();
    }

    /** LP-42: a lot that still waits is taken back; an available one stays. */
    public function cancelWaiting(LoyaltyBook $book, LoyaltyLot $lot, ?int $returnId = null, ?int $userId = null): void
    {
        if ($lot->closed_at !== null || $lot->activated_at !== null || $lot->remaining === 0) {
            return;
        }

        $amount = $lot->remaining;
        $book->account->pending = max(0, $book->account->pending - $amount);
        $this->reduce($lot, $amount, now());
        $book->account->earned_total = max(0, $book->account->earned_total - $amount);
        $this->write($book, LoyaltyOperation::Revoke, -$amount, ['order_id' => $lot->order_id, 'order_return_id' => $returnId, 'lot_id' => $lot->id, 'user_id' => $userId]);
    }

    /**
     * LP-15: takes points from the available lots, the one that burns first first. With `$strict` a shortage refuses;
     * without it the rest becomes debt (LP-24).
     *
     * @param  list<int>  $prefer  lots to take from before the others
     * @return array<int, int> points by lot id
     *
     * @throws LoyaltyException
     */
    public function spend(LoyaltyBook $book, int $points, ?int $orderId, ?int $userId = null, ?int $returnId = null, bool $strict = true, array $prefer = [], LoyaltyOperation $kind = LoyaltyOperation::Spend, ?string $comment = null): array
    {
        if ($points <= 0) {
            return [];
        }

        if ($strict && $book->account->balance < $points) {
            throw new LoyaltyException(__('loyalty.errors.changed'));
        }

        $lots = $this->available($book)->sortBy(fn (LoyaltyLot $lot): string => (in_array($lot->id, $prefer, true) ? '0' : '1')
            .($lot->expires_at?->format('Y-m-d H:i:s') ?? '9999-12-31 00:00:00').sprintf('%020d', $lot->id));
        $left = $points;
        $taken = [];
        $rows = [];
        $now = now();

        foreach ($lots as $lot) {
            if ($left === 0) {
                break;
            }

            $part = min($left, $lot->remaining, $book->account->balance);

            if ($part === 0) {
                continue;
            }

            $this->reduce($lot, $part, $now);
            $book->account->balance -= $part;
            $left -= $part;
            $taken[$lot->id] = $part;
            $rows[] = ['id' => $lot->id, 'points' => $part, 'expires' => $lot->expires_at?->format('Y-m-d H:i:s')];
        }

        if ($left > 0) {
            if ($strict) {
                throw new LoyaltyException(__('loyalty.errors.changed'));
            }

            $book->account->debt += $left;
        }

        if ($kind === LoyaltyOperation::Spend) {
            $book->account->spent_total += $points;
        }

        $this->write($book, $kind, -$points, ['order_id' => $orderId, 'order_return_id' => $returnId, 'user_id' => $userId, 'lots' => $rows, 'comment' => $comment]);
        $this->features->markUsed();

        return $taken;
    }

    /**
     * LP-18, LP-21: points spent by an order come back into the lots they were taken from; a debt is paid first.
     *
     * @param  array<int, int>  $outstanding  points still taken from each lot by the order, in the order of the takes
     */
    public function restore(LoyaltyBook $book, int $points, int $orderId, array $outstanding, ?int $userId = null, ?int $returnId = null): void
    {
        if ($points <= 0) {
            return;
        }

        $now = now();
        $minimum = $now->copy()->addDays($this->settings->points_restore_days)->endOfDay()->startOfSecond();
        $left = $points;
        $rows = [];

        foreach (array_reverse($outstanding, true) as $lotId => $amount) {
            $lot = $book->lots->firstWhere('id', $lotId);
            $part = min($left, $amount);

            if ($lot === null || $part <= 0) {
                continue;
            }

            $left -= $part;
            $rows[] = ['id' => $lot->id, 'points' => $part];
            $debt = min($book->account->debt, $part);
            $book->account->debt -= $debt;
            $back = $part - $debt;

            if ($back === 0) {
                continue;
            }

            // A lot that burned or burns soon lives again for a while.
            if ($lot->expires_at !== null && $lot->expires_at->lessThan($minimum)) {
                $lot->expires_at = $minimum;
            }

            $lot->closed_at = null;
            $lot->activated_at ??= $now;
            $lot->remaining += $back;
            $book->account->balance += $back;
        }

        // What no lot holds (it was taken as debt, or the lot is gone) comes back as a lot of its own.
        if ($left > 0) {
            $debt = min($book->account->debt, $left);
            $book->account->debt -= $debt;

            if ($left - $debt > 0) {
                $this->addLot($book, $orderId, LoyaltyOperation::Restore, $left - $debt, $now, $minimum, true);
            }
        }

        $book->account->spent_total = max(0, $book->account->spent_total - $points);
        $this->write($book, LoyaltyOperation::Restore, $points, ['order_id' => $orderId, 'order_return_id' => $returnId, 'user_id' => $userId, 'lots' => $rows]);
        $this->features->markUsed();
    }

    /**
     * LP-22, LP-23: takes accrued points back: from the lot of the order, then from other available ones (the one that
     * burns last first), the rest becomes debt. Waiting lots of other orders are not touched.
     */
    public function revoke(LoyaltyBook $book, int $points, int $orderId, ?int $returnId = null, ?int $userId = null): void
    {
        if ($points <= 0) {
            return;
        }

        $own = $book->lots->filter(fn (LoyaltyLot $lot): bool => $lot->closed_at === null && $lot->order_id === $orderId && $lot->source === LoyaltyOperation::Accrual);
        $others = $this->available($book)->reject(fn (LoyaltyLot $lot): bool => $own->contains('id', $lot->id))
            ->sortByDesc(fn (LoyaltyLot $lot): string => ($lot->expires_at?->format('Y-m-d H:i:s') ?? '9999-12-31 00:00:00').sprintf('%020d', $lot->id));
        $left = $points;
        $now = now();

        foreach ($own->concat($others) as $lot) {
            if ($left === 0) {
                break;
            }

            $part = min($left, $lot->remaining);

            if ($lot->activated_at === null) {
                $book->account->pending -= $part = min($part, $book->account->pending);
            } else {
                $book->account->balance -= $part = min($part, $book->account->balance);
            }

            $this->reduce($lot, $part, $now);
            $left -= $part;
        }

        $book->account->debt += $left;
        $book->account->earned_total = max(0, $book->account->earned_total - $points);
        $this->write($book, LoyaltyOperation::Revoke, -$points, ['order_id' => $orderId, 'order_return_id' => $returnId, 'user_id' => $userId]);
        $this->features->markUsed();
    }

    /**
     * LP-24: a cancelled return gives the revoked accrual back as a new lot with the terms of the original one.
     */
    public function reinstate(LoyaltyBook $book, Order $order, int $points, int $returnId, ?int $userId): void
    {
        if ($points <= 0) {
            return;
        }

        $original = LoyaltyLot::query()->where('customer_id', $book->account->customer_id)->where('order_id', $order->id)
            ->where('source', LoyaltyOperation::Accrual->value)->orderBy('id')->first();
        $now = now();
        $available = $original->available_at ?? $now;
        $debt = min($book->account->debt, $points);
        $book->account->debt -= $debt;
        $lot = null;

        if ($points - $debt > 0) {
            $lot = $this->addLot($book, $order->id, LoyaltyOperation::Accrual, $points - $debt, $available, $original?->expires_at, $available->lessThanOrEqualTo($now));
        }

        $book->account->earned_total += $points;
        $this->write($book, LoyaltyOperation::Accrual, $points, ['order_id' => $order->id, 'order_return_id' => $returnId, 'user_id' => $userId, 'lot_id' => $lot?->id]);
        $this->features->markUsed();
    }

    /**
     * LP-30: a manual operation. A plus pays a debt first and makes an available lot; a minus never goes below zero.
     *
     * @throws LoyaltyException
     */
    public function adjust(LoyaltyBook $book, int $points, int $userId, string $comment): void
    {
        if ($points < 0) {
            $this->spend($book, -$points, null, $userId, kind: LoyaltyOperation::Adjust, comment: $comment);

            return;
        }

        $now = now();
        $debt = min($book->account->debt, $points);
        $book->account->debt -= $debt;

        if ($points - $debt > 0) {
            $expires = $this->settings->points_expiry_days > 0 ? $now->copy()->addDays($this->settings->points_expiry_days)->endOfDay()->startOfSecond() : null;
            $this->addLot($book, null, LoyaltyOperation::Adjust, $points - $debt, $now, $expires, true);
        }

        $book->account->earned_total += $points;
        $this->write($book, LoyaltyOperation::Adjust, $points, ['user_id' => $userId, 'comment' => $comment]);
        $this->features->markUsed();
    }

    /** NF-154: the account of an anonymized customer is emptied; the journal stays without the free text. */
    public function forfeit(LoyaltyBook $book, ?int $orderId = null): void
    {
        $total = $book->total();
        $now = now();

        foreach ($book->lots as $lot) {
            if ($lot->closed_at === null) {
                $this->reduce($lot, $lot->remaining, $now);
            }
        }

        if ($total === 0 && $book->account->balance + $book->account->pending + $book->account->debt === 0) {
            return;
        }

        $book->account->balance = 0;
        $book->account->pending = 0;
        $book->account->debt = 0;
        $this->write($book, LoyaltyOperation::Forfeit, -$total, ['order_id' => $orderId]);
    }

    /** NF-154. */
    public function eraseComments(int $customerId): void
    {
        DB::table('loyalty_transactions')->where('customer_id', $customerId)->whereNotNull('comment')->update(['comment' => null]);
    }

    /** LP-26: at most one reminder in 30 days. */
    public function markReminded(int $customerId): void
    {
        DB::table('loyalty_accounts')->where('customer_id', $customerId)->update(['expiry_notified_at' => now()]);
    }

    /**
     * The journal rows of one order. A plain read: the caller holds the lock of the order, which every writer of its
     * spend, restore and accrual rows holds too, and the transaction has made no plain read before that lock. A locking
     * read here would lock the journal before the account (D-345) and deadlock with a checkout.
     *
     * @return Collection<int, LoyaltyTransaction>
     */
    public function orderRows(int $customerId, int $orderId): Collection
    {
        return LoyaltyTransaction::query()->where('customer_id', $customerId)->where('order_id', $orderId)->orderBy('id')->get();
    }

    /**
     * What the order still holds of each lot: the spends less the restores.
     *
     * @param  Collection<int, LoyaltyTransaction>  $rows
     * @return array<int, int> points by lot id, in the order of the takes
     */
    public static function outstanding(Collection $rows): array
    {
        $held = [];

        foreach ($rows as $row) {
            if (! in_array($row->kind, [LoyaltyOperation::Spend, LoyaltyOperation::Restore], true)) {
                continue;
            }

            foreach ((array) json_decode((string) $row->lots, true) as $part) {
                $id = (int) ($part['id'] ?? 0);
                $held[$id] = ($held[$id] ?? 0) + ($row->kind === LoyaltyOperation::Spend ? 1 : -1) * (int) ($part['points'] ?? 0);
            }
        }

        return array_filter($held, fn (int $points): bool => $points > 0);
    }

    private function lockAccount(int $customerId): ?LoyaltyAccount
    {
        return LoyaltyAccount::query()->where('customer_id', $customerId)->lockForUpdate()->first();
    }

    /**
     * @return Collection<int, LoyaltyLot>
     */
    private function available(LoyaltyBook $book): Collection
    {
        $now = now();

        return $book->lots->filter(fn (LoyaltyLot $lot): bool => $lot->closed_at === null && $lot->activated_at !== null && $lot->remaining > 0
            && ($lot->expires_at === null || ! $lot->expires_at->lessThan($now)));
    }

    private function addLot(LoyaltyBook $book, ?int $orderId, LoyaltyOperation $source, int $points, CarbonInterface $available, ?CarbonInterface $expires, bool $activated): LoyaltyLot
    {
        $lot = LoyaltyLot::query()->create([
            'customer_id' => $book->account->customer_id, 'order_id' => $orderId, 'source' => $source,
            'amount' => $points, 'remaining' => $points, 'available_at' => $available,
            'activated_at' => $activated ? now() : null, 'expires_at' => $expires,
        ]);
        $book->lots->push($lot);

        if ($activated) {
            $debt = min($book->account->debt, $points);
            $book->account->debt -= $debt;
            $book->account->balance += $points - $debt;
            $this->reduce($lot, $debt, now());
        } else {
            $book->account->pending += $points;
        }

        return $lot;
    }

    private function reduce(LoyaltyLot $lot, int $points, CarbonInterface $now): void
    {
        $lot->remaining -= $points;

        if ($lot->remaining === 0) {
            $lot->closed_at ??= $now;
        }
    }

    private function burn(LoyaltyBook $book, LoyaltyLot $lot, CarbonInterface $now): void
    {
        $amount = $lot->remaining;

        if ($lot->activated_at === null) {
            $book->account->pending = max(0, $book->account->pending - $amount);
        } else {
            $book->account->balance = max(0, $book->account->balance - $amount);
        }

        $this->reduce($lot, $amount, $now);
        $lot->closed_at ??= $now;

        if ($amount > 0) {
            $book->burned += $amount;
            // No `order_id`: its foreign key would lock that order after the account, against a return of it (D-345).
            $this->write($book, LoyaltyOperation::Expire, -$amount, ['lot_id' => $lot->id]);
        }
    }

    /**
     * @param  array{order_id?: int|null, order_return_id?: int|null, lot_id?: int|null, lots?: list<array<string, mixed>>, base?: int|null, percent?: string|null, multiplier?: string|null, user_id?: int|null, comment?: string|null}  $context
     */
    private function write(LoyaltyBook $book, LoyaltyOperation $kind, int $points, array $context): void
    {
        LoyaltyTransaction::query()->create([
            'customer_id' => $book->account->customer_id,
            'kind' => $kind,
            'points' => $points,
            'total_after' => $book->total(),
            'order_id' => $context['order_id'] ?? null,
            'order_return_id' => $context['order_return_id'] ?? null,
            'lot_id' => $context['lot_id'] ?? null,
            'lots' => empty($context['lots']) ? null : json_encode($context['lots']),
            'base' => isset($context['base']) ? intdiv($context['base'], 100).'.'.str_pad((string) ($context['base'] % 100), 2, '0', STR_PAD_LEFT) : null,
            'percent' => $context['percent'] ?? null,
            'multiplier' => $context['multiplier'] ?? null,
            'user_id' => $context['user_id'] ?? null,
            'comment' => isset($context['comment']) ? mb_substr($context['comment'], 0, 255) : null,
            'created_at' => now(),
        ]);
    }
}
