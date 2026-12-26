<?php

declare(strict_types=1);

namespace App\Services\Loyalty;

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
     * `orders.points_discount` = sum of the lines; `points_held` = spent less restored in the journal.
     *
     * @param  list<int>  $orderIds
     * @return list<string>
     */
    public function brokenOrders(array $orderIds): array
    {
        $items = DB::table('order_items')->whereIn('order_id', $orderIds)->groupBy('order_id')
            ->selectRaw('order_id, sum(points_discount) as total')->pluck('total', 'order_id');
        $held = DB::table('loyalty_transactions')->whereIn('order_id', $orderIds)->whereIn('kind', ['spend', 'restore'])->groupBy('order_id')
            ->selectRaw('order_id, sum(points) as total')->pluck('total', 'order_id');
        $broken = [];

        foreach (DB::table('orders')->whereIn('id', $orderIds)->get(['id', 'number', 'points_discount', 'points_held', 'customer_phone']) as $order) {
            $discount = Money::fromRubles((string) $order->points_discount);
            $lines = Money::fromRubles(number_format((float) ($items[$order->id] ?? 0), 2, '.', ''));

            // An erased customer's account was emptied by a forfeit row, not by a restore.
            if ($discount !== $lines || (-1 * (int) ($held[$order->id] ?? 0) !== (int) $order->points_held && (string) $order->customer_phone !== '')) {
                $broken[] = 'order '.$order->number;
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

        return ['checked' => $checked, 'broken' => $broken];
    }
}
