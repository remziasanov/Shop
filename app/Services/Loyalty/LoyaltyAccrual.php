<?php

declare(strict_types=1);

namespace App\Services\Loyalty;

use App\Enums\CompanyPointsMode;
use App\Enums\ReferralStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Returns\ReturnAmounts;
use App\Settings\B2bSettings;
use App\Settings\LoyaltySettings;
use App\Support\Money;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * LP-04…LP-07: the points of a completed request, inside the transaction of the status change (the request is locked
 * first, the account last). Once per request. Nothing is read while the switch is off or the request has no customer.
 */
final class LoyaltyAccrual
{
    public function __construct(
        private readonly LoyaltyFeatures $features,
        private readonly LoyaltySettings $settings,
        private readonly LoyaltyLedger $ledger,
        private readonly ReturnAmounts $amounts,
        private readonly ReferralFeatures $referralFeatures,
        private readonly ReferralRewards $referrals,
    ) {}

    /** Sets `points_accrued` and `points_accrued_at` on the request; the caller saves it. */
    public function accrue(Order $order): void
    {
        if (! $this->features->enabled() || $order->customer_id === null || $order->points_accrued_at !== null) {
            return;
        }

        // CO-05: «company_points = none» — nothing for orders of companies.
        if ($order->customer_company_id !== null && app(B2bSettings::class)->company_points === CompanyPointsMode::None) {
            return;
        }

        // One query: the positions, whether the customer may take part, the multiplier of the order's group and, once
        // invitations exist, the open invitation of this friend (LP-40).
        $items = OrderItem::query()->where('order_id', $order->id)->orderBy('id')
            ->select('order_items.*')
            ->when($this->referralFeatures->used() && $this->referralFeatures->enabled(), fn ($query) => $query->selectSub(
                DB::table('loyalty_referrals')->where('friend_id', $order->customer_id)->whereIn('status', [ReferralStatus::Registered->value, ReferralStatus::Review->value])->whereNull('order_id')->select('id'),
                'loyalty_referral'))
            ->selectSub(DB::table('customers')->where('id', $order->customer_id)->where('is_blocked', false)->whereNull('anonymized_at')->selectRaw('count(*)'), 'loyalty_eligible')
            ->selectSub(DB::table('customer_groups')->where('id', (int) $order->customer_group_id)->select('loyalty_multiplier'), 'loyalty_multiplier')
            ->selectSub(DB::table('loyalty_accounts')->where('customer_id', $order->customer_id)->selectRaw('count(*)'), 'loyalty_account')
            ->get();
        $first = $items->first();
        // Both accounts of an invitation are locked before anything touches one of them (NF-152).
        $lock = $first?->getAttribute('loyalty_referral') === null ? null : $this->referrals->lock((int) $first->getAttribute('loyalty_referral'));
        $this->points($order, $items, $first, $lock);

        if ($lock !== null) {
            $this->referrals->orderCompleted($lock, $order, $items);
            $lock->save();
        }
    }

    /**
     * @param  Collection<int, OrderItem>  $items
     */
    private function points(Order $order, Collection $items, ?OrderItem $first, ?ReferralLock $lock): void
    {
        if ($first === null || (int) $first->getAttribute('loyalty_eligible') === 0) {
            return;
        }

        $multiplier = (string) ($first->getAttribute('loyalty_multiplier') ?? '1');
        $base = array_sum($this->amounts->nets($order, $items));

        if (! $this->settings->points_accrue_on_certificate) {
            $base = LoyaltyCalculator::certificateBase($base, Money::fromRubles((string) $order->total), Money::fromRubles($order->certificate_amount ?? '0'));
        }

        if ($base < $this->settings->points_min_order * 100) {
            return;
        }

        $percent = $this->settings->points_accrual_percent;
        $points = LoyaltyCalculator::accrual($base, LoyaltyCalculator::hundredths($percent), LoyaltyCalculator::hundredths($multiplier));

        if ($points === 0) {
            return;
        }

        // A first accrual makes the account before any locking read of it: such a read of a missing row locks a gap of
        // the index, and first accruals of different customers then deadlock (NF-152).
        if ($lock === null && (int) $first->getAttribute('loyalty_account') === 0) {
            $this->ledger->ensureAccounts([(int) $order->customer_id]);
        }

        // With an invitation the book is shared with the bonus and written once (NF-151).
        $book = $lock === null ? $this->ledger->open((int) $order->customer_id, create: true) : $lock->book((int) $order->customer_id, create: true);
        assert($book !== null);
        $this->ledger->accrue($book, $order->id, $points, $base, $percent, $multiplier);

        if ($lock === null) {
            $this->ledger->save($book);
        }
        $order->forceFill(['points_accrued' => $points, 'points_accrued_at' => now()]);
    }
}
