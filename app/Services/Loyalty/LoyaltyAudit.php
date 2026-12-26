<?php

declare(strict_types=1);

namespace App\Services\Loyalty;

use App\Enums\LoyaltyOperation;
use App\Enums\ReferralStatus;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * NF-152, LP-02: the invariants of points (read only) for `shop:loyalty --audit` and `shop:doctor`.
 */
final class LoyaltyAudit
{
    private const CHUNK = 500;

    /**
     * «customer N» and «order N» of what disagrees among these accounts and orders.
     *
     * @param  list<int>  $customerIds
     * @return list<string>
     */
    public function broken(array $customerIds): array
    {
        $lots = DB::table('loyalty_lots')->whereIn('customer_id', $customerIds)->get(['customer_id', 'amount', 'remaining', 'activated_at', 'closed_at'])->groupBy('customer_id');
        $journal = DB::table('loyalty_transactions')->whereIn('customer_id', $customerIds)->groupBy('customer_id')
            ->selectRaw('customer_id, sum(points) as total')->pluck('total', 'customer_id');
        $broken = [];

        foreach (DB::table('loyalty_accounts')->whereIn('customer_id', $customerIds)->orderBy('customer_id')->get() as $account) {
            $own = $lots->get($account->customer_id, new Collection);
            $open = $own->whereNull('closed_at');
            $ok = (int) $open->whereNotNull('activated_at')->sum('remaining') === (int) $account->balance
                && (int) $open->whereNull('activated_at')->sum('remaining') === (int) $account->pending
                && (int) ($journal[$account->customer_id] ?? 0) === (int) $account->balance + (int) $account->pending - (int) $account->debt
                && $own->every(fn (object $lot): bool => (int) $lot->remaining <= (int) $lot->amount && ($lot->closed_at === null || (int) $lot->remaining === 0));

            if (! $ok) {
                $broken[] = 'customer '.$account->customer_id;
            }
        }

        return $broken;
    }

    /**
     * `orders.points_discount` = sum of the lines and no more than the goods take (LP-12: a rouble stays in every line,
     * the manual discount keeps its money); `points_held` = spent less restored in the journal.
     *
     * @param  list<int>  $orderIds
     * @return list<string>
     */
    public function brokenOrders(array $orderIds): array
    {
        $items = DB::table('order_items')->whereIn('order_id', $orderIds)->get(['order_id', 'total', 'auto_discount', 'promo_discount', 'points_discount'])->groupBy('order_id');
        $held = DB::table('loyalty_transactions')->whereIn('order_id', $orderIds)
            ->whereIn('kind', [LoyaltyOperation::Spend->value, LoyaltyOperation::Restore->value])->groupBy('order_id')
            ->selectRaw('order_id, sum(points) as total')->pluck('total', 'order_id');
        $broken = [];

        foreach (DB::table('orders')->whereIn('id', $orderIds)->get(['id', 'number', 'items_total', 'auto_discount', 'promo_discount', 'manual_discount', 'points_discount', 'points_held', 'customer_phone', 'total', 'delivery_price']) as $order) {
            $discount = Money::fromRubles((string) $order->points_discount);
            $lines = 0;
            $rows = 0;

            foreach ($items->get($order->id, new Collection) as $item) {
                $lines += Money::fromRubles((string) $item->points_discount);
                $rows += Money::fromRubles((string) $item->total) > Money::fromRubles((string) $item->auto_discount) + Money::fromRubles((string) $item->promo_discount) ? 1 : 0;
            }

            $room = Money::fromRubles((string) $order->items_total) - Money::fromRubles((string) $order->auto_discount) - Money::fromRubles((string) $order->promo_discount)
                - Money::fromRubles((string) $order->manual_discount) - $rows * LoyaltyCalculator::POINT_KOPECKS;

            // LP-16: the total of a request paid with points follows the formula.
            $money = fn (mixed $value): int => Money::fromRubles($value);
            $formula = max(0, $money($order->items_total) - $money($order->auto_discount) - $money($order->promo_discount)
                - $money($order->manual_discount) - $discount + $money($order->delivery_price));

            if ($discount > 0 && $formula !== $money($order->total)) {
                $broken[] = 'order '.$order->number;

                continue;
            }

            // An erased customer's account was emptied by a forfeit row, not by a restore.
            if ($discount !== $lines || ($discount > 0 && $discount > $room)
                || (-1 * (int) ($held[$order->id] ?? 0) !== (int) $order->points_held && (string) $order->customer_phone !== '')) {
                $broken[] = 'order '.$order->number;
            }
        }

        return $broken;
    }

    /**
     * The states of an invitation that carries a bonus.
     *
     * @return list<string>
     */
    public static function paidStates(): array
    {
        return [ReferralStatus::Qualified->value, ReferralStatus::Rewarded->value];
    }

    /**
     * NF-152: an invitation with a bonus has the journal rows of its snapshot.
     *
     * @param  list<int>  $referralIds
     * @return list<string>
     */
    public function brokenReferrals(array $referralIds): array
    {
        $friendKind = LoyaltyOperation::ReferralFriend->value;
        $referrerKind = LoyaltyOperation::ReferralReferrer->value;
        $referrals = DB::table('loyalty_referrals')->whereIn('id', $referralIds)->whereIn('status', self::paidStates())
            ->orderBy('id')->get(['id', 'referrer_id', 'friend_id', 'order_id', 'friend_points', 'referrer_points']);
        // Bonus rows and the revocations of bonus lots (a bonus may be cancelled by a return and made again).
        $rows = DB::table('loyalty_transactions as t')->join('loyalty_lots as l', 'l.id', '=', 't.lot_id')
            ->whereIn('t.customer_id', $referrals->pluck('friend_id')->merge($referrals->pluck('referrer_id'))->unique()->all())
            ->whereIn('l.source', [$friendKind, $referrerKind])
            ->whereIn('t.kind', [$friendKind, $referrerKind, LoyaltyOperation::Revoke->value])
            ->get(['t.customer_id', 'l.source', 't.order_id', 't.points'])
            ->groupBy(fn (object $row): string => $row->customer_id.'|'.$row->source);
        $broken = [];

        foreach ($referrals as $referral) {
            $sum = fn (int $customerId, string $kind): int => (int) $rows->get($customerId.'|'.$kind, new Collection)
                // A removed order leaves the rows without its number.
                ->filter(fn (object $row): bool => $referral->order_id === null || $row->order_id === null || (int) $row->order_id === (int) $referral->order_id)
                ->sum('points');

            if ($sum((int) $referral->friend_id, $friendKind) !== (int) $referral->friend_points
                || $sum((int) $referral->referrer_id, $referrerKind) !== (int) $referral->referrer_points) {
                $broken[] = 'referral '.$referral->id;
            }
        }

        return $broken;
    }

    /**
     * Every account and every order with points, in chunks.
     *
     * @return array{checked: int, broken: list<string>}
     */
    public function all(): array
    {
        $checked = 0;
        $broken = [];

        DB::table('loyalty_accounts')->select(['id', 'customer_id'])->chunkById(self::CHUNK, function (Collection $chunk) use (&$checked, &$broken): void {
            $ids = $chunk->pluck('customer_id')->map(fn (mixed $id): int => (int) $id)->all();
            $checked += count($ids);
            array_push($broken, ...$this->broken($ids));
        });

        DB::table('orders')->select('id')->where(fn ($query) => $query->where('points_discount', '>', 0)->orWhere('points_held', '>', 0))
            ->chunkById(self::CHUNK, function (Collection $chunk) use (&$broken): void {
                array_push($broken, ...$this->brokenOrders($chunk->pluck('id')->map(fn (mixed $id): int => (int) $id)->all()));
            });

        DB::table('loyalty_referrals')->select('id')->whereIn('status', self::paidStates())
            ->chunkById(self::CHUNK, function (Collection $chunk) use (&$broken): void {
                array_push($broken, ...$this->brokenReferrals($chunk->pluck('id')->map(fn (mixed $id): int => (int) $id)->all()));
            });

        return ['checked' => $checked, 'broken' => $broken];
    }
}
