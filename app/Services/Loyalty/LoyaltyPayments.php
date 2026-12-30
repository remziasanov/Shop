<?php

declare(strict_types=1);

namespace App\Services\Loyalty;

use App\Enums\AuditAction;
use App\Enums\CheckoutChoice;
use App\Enums\CompanyPointsMode;
use App\Enums\LoyaltyOperation;
use App\Exceptions\CartChangedException;
use App\Exceptions\LoyaltyException;
use App\Exceptions\SalesException;
use App\Models\Cart;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderReturn;
use App\Models\OrderReturnItem;
use App\Models\User;
use App\Services\Bundles\BundleAllocator;
use App\Services\Cart\CartPricingResult;
use App\Services\Cart\CartSummary;
use App\Services\Customers\Companies\CompanyAccess;
use App\Services\Returns\ReturnLineState;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use App\Settings\B2bSettings;
use App\Settings\LoyaltySettings;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Points on orders (LP-11…LP-18, LP-21…LP-24): spending at checkout and by staff, the editor, giving back on
 * cancellation and deletion, returns. `orders.points_held` is how many points the order holds now.
 *
 * Every method that takes an order expects it to be locked by the caller's transaction (order, products, variants,
 * promo code, certificate first, D-345); the account is locked here, last.
 */
final class LoyaltyPayments
{
    public function __construct(
        private readonly LoyaltyFeatures $features,
        private readonly LoyaltySettings $settings,
        private readonly LoyaltyLedger $ledger,
        private readonly LoyaltyNotices $notices,
        private readonly PointsAllocator $allocator,
        private readonly PermissionService $permissions,
        private readonly AuditLogger $audit,
        private readonly BundleAllocator $bundles,
    ) {}

    /**
     * The account as it would be once brought in order, in one query and without writing (LP-08, NF-151).
     *
     * @return array{exists: bool, balance: int, pending: int, debt: int}
     */
    public function view(int $customerId): array
    {
        $now = now()->format('Y-m-d H:i:s');
        $lots = fn () => DB::table('loyalty_lots as l')->whereColumn('l.customer_id', 'a.customer_id')->whereNull('l.closed_at')
            ->selectRaw('coalesce(sum(l.remaining), 0)');
        $settled = $this->features->enabled();

        $query = DB::table('loyalty_accounts as a')->where('a.customer_id', $customerId)->select(['a.balance', 'a.pending', 'a.debt']);

        if ($settled) {
            $query->selectSub($lots()->whereNotNull('l.activated_at')->where('l.expires_at', '<', $now), 'burned')
                ->selectSub($lots()->whereNull('l.activated_at')->where('l.expires_at', '<', $now), 'lapsed')
                ->selectSub($lots()->whereNull('l.activated_at')->where('l.available_at', '<=', $now)
                    ->where(fn ($inner) => $inner->whereNull('l.expires_at')->orWhere('l.expires_at', '>=', $now)), 'due');
        }

        $row = $query->first();

        if ($row === null) {
            return ['exists' => false, 'balance' => 0, 'pending' => 0, 'debt' => 0];
        }

        $due = (int) ($row->due ?? 0);
        $debt = (int) $row->debt;

        return [
            'exists' => true,
            'balance' => max(0, (int) $row->balance - (int) ($row->burned ?? 0)) + max(0, $due - $debt),
            'pending' => max(0, (int) $row->pending - $due - (int) ($row->lapsed ?? 0)),
            'debt' => max(0, $debt - $due),
        ];
    }

    /** LP-13: whether the applied promo code forbids spending. */
    public function blockedByPromo(int $promoDiscount): bool
    {
        return ! $this->settings->points_with_promo && $promoDiscount > 0;
    }

    /**
     * LP-12, LP-13: the sum the settings ask for and the combination with a promo code.
     *
     * @param  array<int|string, int>  $rests
     */
    private function maySpendOn(array $rests, int $promoDiscount): bool
    {
        return ! $this->blockedByPromo($promoDiscount) && array_sum($rests) >= $this->settings->points_spend_min_order * 100;
    }

    /**
     * What is left of every line of the order part of a cart after the automatic discounts and the promo code.
     *
     * @return array<int, int> cart item id => kopecks
     */
    public function cartRests(CartSummary $summary, ?CartPricingResult $pricing): array
    {
        $rests = [];

        foreach ($summary->lines as $line) {
            if ($line->product !== null && ! $line->unavailable && $line->target !== CheckoutChoice::Reservation) {
                $rests[$line->item->id] = max(0, $line->lineTotal - ($pricing?->lineDiscount($line->item->id) ?? 0));
            }
        }

        ksort($rests);

        return $rests;
    }

    /**
     * What the checkout or the cart page may offer (LP-11…LP-13). Null when the viewer takes no part.
     *
     * @param  array<int|string, int>  $rests  what is left of every line of the order part
     * @return array{balance: int, debt: int, max: int, reason: string|null}|null
     */
    public function offer(?Customer $customer, ?CustomerGroup $group, array $rests, int $promoDiscount): ?array
    {
        if (! $this->features->enabled() || $customer === null || ! LoyaltyFeatures::mayTakePart($customer) || LoyaltyFeatures::multiplier($group) === 0 || $this->companyPointsBlocked($customer)) {
            return null;
        }

        $account = $this->view($customer->id);

        if ($account['balance'] === 0 && $account['debt'] === 0) {
            return null;
        }

        $reason = match (true) {
            $account['debt'] > 0 => 'debt',
            $this->blockedByPromo($promoDiscount) => 'promo',
            array_sum($rests) < $this->settings->points_spend_min_order * 100 => 'min_order',
            default => null,
        };

        return [
            'balance' => $account['balance'],
            'debt' => $account['debt'],
            'max' => $reason === null ? LoyaltyCalculator::limit($account['balance'], $rests, $this->settings->points_spend_limit_percent) : 0,
            'reason' => $reason,
        ];
    }

    /**
     * LP-15: the points of a new order of a checkout: locks and settles the account, checks the number against what the
     * page showed and lowers the total. {@see complete()} writes the spend after the certificate.
     *
     * @throws CartChangedException
     */
    public function checkout(Order $order, Cart $cart, ?Customer $customer, ?CustomerGroup $group, ?int $shown): ?PendingSpend
    {
        $requested = (int) $cart->points_to_spend;

        if ($requested <= 0 || ! $this->features->enabled() || $customer === null || ! LoyaltyFeatures::mayTakePart($customer) || LoyaltyFeatures::multiplier($group) === 0 || $this->companyPointsBlocked($customer)) {
            if ((int) $shown > 0) {
                throw $this->changed();
            }

            return null;
        }

        $book = $this->ledger->open($customer->id);
        $rests = $this->rests($order->items);
        $points = 0;

        if ($book !== null && $book->account->debt === 0 && $this->maySpendOn($rests, Money::fromRubles((string) $order->promo_discount))) {
            $points = min($requested, LoyaltyCalculator::limit($book->account->balance, $rests, $this->settings->points_spend_limit_percent));
        }

        if ($shown !== null && $points !== $shown) {
            throw $this->changed();
        }

        if ($points === 0) {
            if ($book !== null) {
                $this->ledger->save($book);
            }

            return null;
        }

        $this->apply($order, $rests, $points);

        return new PendingSpend($book, $points);
    }

    /** Writes the spend of {@see checkout()} or {@see manual()}. */
    public function complete(Order $order, PendingSpend $pending, ?User $actor = null): void
    {
        $this->ledger->spend($pending->book, $pending->points, $order->id, $actor?->id);
        $this->ledger->save($pending->book);

        if ($actor !== null) {
            $this->auditSpend($order, $pending->points, $actor);
            $this->notices->spentByStaff($order, $pending->points);
        }
    }

    /**
     * LP-17: how many points a staff member may set on a new order, or a refusal.
     *
     * @param  array<int|string, int>  $rests
     *
     * @throws SalesException
     */
    public function quoteStaff(User $actor, ?int $customerId, array $rests, int $promoDiscount, int $manualDiscount, int $requested): int
    {
        $this->assertStaff($actor);
        $customer = $customerId === null ? null : Customer::query()->find($customerId);

        if ($customer === null || ! LoyaltyFeatures::mayTakePart($customer) || LoyaltyFeatures::multiplier($customer->effectiveGroup()) === 0) {
            throw new LoyaltyException(__('loyalty.errors.no_customer'));
        }

        $account = $this->view($customer->id);
        $max = $account['debt'] > 0 || ! $this->maySpendOn($rests, $promoDiscount) ? 0
            : LoyaltyCalculator::limit($account['balance'], $rests, $this->settings->points_spend_limit_percent, $manualDiscount);
        if ($requested > $max) {
            throw new LoyaltyException(trans_choice('loyalty.errors.over_limit', $max, ['count' => $max]));
        }

        return $requested;
    }

    /**
     * CO-05: no points are taken for an order of a company when the shop chose so.
     *
     * @throws LoyaltyException
     */
    public function assertCompanyAllows(Order $order): void
    {
        if ($order->customer_company_id !== null && app(B2bSettings::class)->company_points === CompanyPointsMode::None) {
            throw new LoyaltyException(__('loyalty.errors.no_customer'));
        }
    }

    /**
     * LP-17: the points of a new manual order, in the transaction that creates it.
     *
     * @throws SalesException
     */
    public function manual(Order $order, int $requested, User $actor): ?PendingSpend
    {
        if ($requested <= 0) {
            return null;
        }

        $this->assertCompanyAllows($order);
        $rests = $this->rests($order->items()->orderBy('id')->get());
        $book = $order->customer_id === null ? null : $this->ledger->open((int) $order->customer_id);
        $points = $this->quoteStaff($actor, $order->customer_id, $rests, Money::fromRubles((string) $order->promo_discount), Money::fromRubles((string) $order->manual_discount), $requested);

        // Checked again against the locked account.
        if ($book === null || $book->account->debt > 0 || $book->account->balance < $points) {
            throw new LoyaltyException(__('loyalty.errors.changed'));
        }

        $this->apply($order, $rests, $points);

        return new PendingSpend($book, $points);
    }

    /**
     * LP-17: the points of an edited order (whole points). Never more than the order already has unless the staff member
     * asked for more; less when the limit fell. The limit of the settings is applied again when `$changed` (positions,
     * prices or a discount changed); that every line keeps a rouble and the manual discount its money is held on every
     * save.
     *
     * @param  array<int, int>  $rests  what is left of every planned line after the automatic discounts and the promo code
     *
     * @throws SalesException
     */
    public function editorPoints(Order $order, array $rests, int $promoDiscount, int $manualDiscount, bool $changed, ?int $requested, User $actor): int
    {
        $old = self::points($order);

        if ($requested !== null && $requested !== $old) {
            $this->assertStaff($actor, spending: $requested > $old);
        } else {
            $requested = null;
        }

        if ($requested === null && ! $changed) {
            return min($old, LoyaltyCalculator::limit(PHP_INT_MAX, $rests, 100, $manualDiscount));
        }

        $max = LoyaltyCalculator::limit(PHP_INT_MAX, $rests, $this->settings->points_spend_limit_percent, $manualDiscount);

        if ($requested === null) {
            return min($old, $max);
        }

        if ($requested < 0) {
            throw new LoyaltyException(trans_choice('loyalty.errors.over_limit', $max, ['count' => $max]));
        }

        if ($requested <= $old) {
            return min($requested, $max);
        }

        $this->assertCompanyAllows($order);

        $customer = $order->customer_id === null ? null : Customer::query()->find($order->customer_id);

        if ($customer === null || ! LoyaltyFeatures::mayTakePart($customer) || LoyaltyFeatures::multiplier($customer->effectiveGroup()) === 0) {
            throw new LoyaltyException(__('loyalty.errors.no_customer'));
        }

        $account = $this->view($customer->id);
        // LP-12, LP-13: the same conditions as at checkout forbid taking more.
        $max = min($max, $old + ($account['debt'] > 0 || ! $this->maySpendOn($rests, $promoDiscount) ? 0 : $account['balance']));

        if ($requested > $max) {
            throw new LoyaltyException(trans_choice('loyalty.errors.over_limit', $max, ['count' => $max]));
        }

        return $requested;
    }

    /** CO-05: the buyer acts for a company and company orders take no points; nothing is read for others (NF-176). */
    private function companyPointsBlocked(Customer $customer): bool
    {
        return $customer->in_companies && app(CompanyAccess::class)->pointsBlocked($customer);
    }

    /**
     * LP-17: moves the difference between the old and the new points of an edited order. The caller writes the columns.
     *
     * @throws SalesException
     */
    public function applyEdit(Order $order, int $points, User $actor): void
    {
        $old = self::points($order);
        $held = (int) $order->points_held;

        if ($points < $old) {
            $back = min($held, $old - $points);
            $this->giveBack($order, $back, $actor->id);
            $order->forceFill(['points_held' => $held - $back]);

            return;
        }

        if ($points === $old) {
            return;
        }

        $more = $points - $old;
        $book = $order->customer_id === null ? null : $this->ledger->open((int) $order->customer_id);

        if ($book === null || $book->account->debt > 0 || $book->account->balance < $more) {
            throw new LoyaltyException(__('loyalty.errors.changed'));
        }

        $this->ledger->spend($book, $more, $order->id, $actor->id);
        $this->ledger->save($book);
        $order->forceFill(['points_held' => $held + $more]);
        $this->auditSpend($order, $more, $actor);
        $this->notices->spentByStaff($order, $more);
    }

    /**
     * The shares of the lines of an edited order (LP-14).
     *
     * @param  array<int, int>  $rests
     * @return array<int, int>
     */
    public function shares(array $rests, int $points): array
    {
        return $this->allocator->allocate($rests, $points * LoyaltyCalculator::POINT_KOPECKS);
    }

    /**
     * LP-18: cancelling and deleting give the points back. Nothing, and no query, for an order that holds none. The
     * caller saves the order.
     */
    public function restoreAll(Order $order, ?int $userId): bool
    {
        $held = (int) $order->points_held;

        if ($held <= 0 || $order->customer_id === null) {
            return false;
        }

        $this->giveBack($order, $held, $userId);
        $order->forceFill(['points_held' => 0]);

        return true;
    }

    /**
     * LP-21, LP-22: what posting these return lines does with points. Reads the journal only for an order with points.
     *
     * @param  Collection<int, OrderReturnItem>  $lines
     * @param  array<int|string, ReturnLineState>  $states
     */
    public function planReturn(Order $order, Collection $lines, array $states, bool $full): ?ReturnPoints
    {
        $held = (int) $order->points_held;
        $accrued = (int) $order->points_accrued;

        if ($order->customer_id === null || ($held <= 0 && $accrued <= 0)) {
            return null;
        }

        $rows = $this->ledger->orderRows((int) $order->customer_id, $order->id);
        $returning = [];
        $net = 0;

        foreach ($lines as $line) {
            $key = ReturnLineState::keyOf($line->order_item_id, $line->order_item_component_id);
            $returning[$key] = ($returning[$key] ?? 0) + $line->qty;
            $net += Money::fromRubles($line->calc_amount);
        }

        $restore = $held > 0 && $this->settings->points_restore_on_return ? min($held, $this->restorable($states, $returning)) : 0;
        $revoke = 0;

        if ($accrued > 0) {
            $original = (int) $rows->first(fn ($row): bool => $row->kind === LoyaltyOperation::Accrual && $row->order_return_id === null)?->points;
            $total = array_sum(array_map(fn (ReturnLineState $state): int => $state->net, $states));
            $revoke = LoyaltyCalculator::revocation($original, $accrued, $net, $total, $full);
        }

        return new ReturnPoints($restore, $revoke, $rows);
    }

    /** LP-21, LP-22: after the certificate. The caller has lowered the columns of the order already. */
    public function postReturn(Order $order, OrderReturn $return, ReturnPoints $plan, int $userId): void
    {
        if ($plan->isEmpty()) {
            return;
        }

        $outstanding = LoyaltyLedger::outstanding($plan->rows);
        $book = $this->ledger->open((int) $order->customer_id, create: true, also: array_keys($outstanding));
        assert($book !== null);
        $this->ledger->restore($book, $plan->restore, $order->id, $outstanding, $userId, $return->id);
        $this->ledger->revoke($book, $plan->revoke, $order->id, $return->id, $userId);

        if ($order->isErased()) {
            $this->ledger->forfeit($book, $order->id);
        }

        $this->ledger->save($book);
    }

    /**
     * LP-24: cancelling a return takes the returned points again (a shortage becomes debt) and gives the revoked ones
     * back. The caller saves the order.
     */
    public function cancelReturn(Order $order, OrderReturn $return, int $userId): void
    {
        $restored = (int) $return->points_restored;
        $revoked = (int) $return->points_revoked;

        if (($restored === 0 && $revoked === 0) || $order->customer_id === null) {
            return;
        }

        $rows = $this->ledger->orderRows((int) $order->customer_id, $order->id);
        $book = $this->ledger->open((int) $order->customer_id, create: true);
        assert($book !== null);

        if ($restored > 0) {
            $prefer = [];

            foreach ($rows->where('order_return_id', $return->id) as $row) {
                foreach ((array) json_decode((string) $row->lots, true) as $part) {
                    $prefer[] = (int) ($part['id'] ?? 0);
                }
            }

            $this->ledger->spend($book, $restored, $order->id, $userId, $return->id, strict: false, prefer: $prefer);
        }

        $this->ledger->reinstate($book, $order, $revoked, $return->id, $userId);

        if ($order->isErased()) {
            $this->ledger->forfeit($book, $order->id);
        }

        $this->ledger->save($book);
        $order->forceFill(['points_held' => $order->points_held + $restored, 'points_accrued' => $order->points_accrued + $revoked]);
    }

    /** The points discount of an order in whole points. */
    public static function points(Order $order): int
    {
        return intdiv(Money::fromRubles($order->points_discount ?? '0'), LoyaltyCalculator::POINT_KOPECKS);
    }

    /**
     * @param  iterable<OrderItem>  $items
     * @return array<int, int> item id => kopecks left after the automatic discounts and the promo code
     */
    public function rests(iterable $items): array
    {
        $rests = [];

        foreach ($items as $item) {
            $rests[$item->id] = max(0, Money::fromRubles((string) $item->total) - Money::fromRubles($item->auto_discount ?? '0') - Money::fromRubles($item->promo_discount ?? '0'));
        }

        ksort($rests);

        return $rests;
    }

    /**
     * LP-21: the points of the returned units, in proportion, counted over the returns together so that nothing is lost
     * to rounding.
     *
     * @param  array<int|string, ReturnLineState>  $states
     * @param  array<int|string, int>  $returning
     */
    private function restorable(array $states, array $returning): int
    {
        $shares = $this->lineShares($states);
        $before = 0;
        $after = 0;

        foreach ($states as $key => $state) {
            $sold = $state->sold();

            if ($sold <= 0 || $shares[$key] === 0) {
                continue;
            }

            $before += (int) bcdiv(bcmul((string) $shares[$key], (string) min($sold, $state->returned)), (string) $sold, 0);
            $after += (int) bcdiv(bcmul((string) $shares[$key], (string) min($sold, $state->returned + ($returning[$key] ?? 0))), (string) $sold, 0);
        }

        return intdiv($after, LoyaltyCalculator::POINT_KOPECKS) - intdiv($before, LoyaltyCalculator::POINT_KOPECKS);
    }

    /**
     * The points discount by line of a return; the share of a bundle line is split between its components (BN-43).
     *
     * @param  array<int|string, ReturnLineState>  $states
     * @return array<int|string, int>
     */
    private function lineShares(array $states): array
    {
        $shares = [];
        $bundles = [];

        foreach ($states as $key => $state) {
            if ($state->component === null) {
                $shares[$key] = Money::fromRubles($state->item->points_discount ?? '0');
            } else {
                $bundles[$state->item->id][$key] = $state;
            }
        }

        foreach ($bundles as $parts) {
            $item = $parts[array_key_first($parts)]->item;
            $split = $this->bundles->allocate(Money::fromRubles($item->points_discount ?? '0'), array_values(array_map(
                fn (ReturnLineState $state): array => ['base' => Money::fromRubles((string) $state->component?->amount), 'units' => (int) $state->component?->qty],
                $parts,
            )));
            $position = 0;

            foreach ($parts as $key => $state) {
                $shares[$key] = $split[$position++];
            }
        }

        return $shares;
    }

    private function giveBack(Order $order, int $points, ?int $userId): void
    {
        if ($points <= 0 || $order->customer_id === null) {
            return;
        }

        $outstanding = LoyaltyLedger::outstanding($this->ledger->orderRows((int) $order->customer_id, $order->id));
        $book = $this->ledger->open((int) $order->customer_id, create: true, also: array_keys($outstanding));
        assert($book !== null);
        $this->ledger->restore($book, $points, $order->id, $outstanding, $userId);

        // NF-154: an erased customer keeps no points.
        if ($order->isErased()) {
            $this->ledger->forfeit($book, $order->id);
        }

        $this->ledger->save($book);
    }

    /**
     * Puts the points on the order: the shares of the lines, the discount and the total. The order is saved here.
     *
     * @param  array<int, int>  $rests
     */
    private function apply(Order $order, array $rests, int $points): void
    {
        $shares = array_filter($this->allocator->allocate($rests, $points * LoyaltyCalculator::POINT_KOPECKS));
        $case = 'CASE id';

        // Integers only in the expression.
        foreach ($shares as $id => $share) {
            $case .= ' WHEN '.(int) $id.' THEN '.sprintf('%d.%02d', intdiv($share, 100), $share % 100);
        }

        OrderItem::query()->where('order_id', $order->id)->whereKey(array_keys($shares))->update(['points_discount' => DB::raw($case.' ELSE 0 END')]);

        if ($order->relationLoaded('items')) {
            foreach ($order->items as $item) {
                $item->setAttribute('points_discount', Money::toRubles($shares[$item->id] ?? 0));
                $item->syncOriginalAttribute('points_discount');
            }
        }

        $order->forceFill([
            'points_discount' => Money::toRubles($points * LoyaltyCalculator::POINT_KOPECKS),
            'points_held' => $points,
            'total' => Money::toRubles(Money::fromRubles((string) $order->total) - $points * LoyaltyCalculator::POINT_KOPECKS),
        ])->save();
    }

    private function auditSpend(Order $order, int $points, User $actor): void
    {
        $this->audit->record(AuditAction::LoyaltySpentByStaff, $actor, $order, ['number' => (string) $order->number, 'points' => $points]);
    }

    /**
     * @throws LoyaltyException
     */
    private function assertStaff(User $actor, bool $spending = true): void
    {
        if (! $this->permissions->allows($actor, 'loyalty.spend')) {
            throw new LoyaltyException(__('loyalty.errors.forbidden'));
        }

        // Giving points back works with the switch off too (LP-01).
        if ($spending && ! $this->features->enabled()) {
            throw new LoyaltyException(__('loyalty.errors.disabled'));
        }
    }

    private function changed(): CartChangedException
    {
        return new CartChangedException([__('loyalty.errors.changed')], points: true);
    }
}
