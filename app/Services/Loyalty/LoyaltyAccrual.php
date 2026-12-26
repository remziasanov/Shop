<?php

declare(strict_types=1);

namespace App\Services\Loyalty;

use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Returns\ReturnAmounts;
use App\Settings\LoyaltySettings;
use App\Support\Money;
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
    ) {}

    /** Sets `points_accrued` and `points_accrued_at` on the request; the caller saves it. */
    public function accrue(Order $order): void
    {
        if (! $this->features->enabled() || $order->customer_id === null || $order->points_accrued_at !== null) {
            return;
        }

        // One query: the positions, whether the customer may take part and the multiplier of the order's group.
        $items = OrderItem::query()->where('order_id', $order->id)->orderBy('id')
            ->select('order_items.*')
            ->selectSub(DB::table('customers')->where('id', $order->customer_id)->where('is_blocked', false)->whereNull('anonymized_at')->selectRaw('count(*)'), 'loyalty_eligible')
            ->selectSub(DB::table('customer_groups')->where('id', (int) $order->customer_group_id)->select('loyalty_multiplier'), 'loyalty_multiplier')
            ->get();
        $first = $items->first();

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

        $book = $this->ledger->open((int) $order->customer_id, create: true);
        assert($book !== null);
        $this->ledger->accrue($book, $order->id, $points, $base, $percent, $multiplier);
        $this->ledger->save($book);
        $order->forceFill(['points_accrued' => $points, 'points_accrued_at' => now()]);
    }
}
