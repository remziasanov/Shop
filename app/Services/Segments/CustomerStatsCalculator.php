<?php

declare(strict_types=1);

namespace App\Services\Segments;

use App\Models\Customer;
use App\Models\CustomerStat;
use App\Services\Marketing\MarketingFeatures;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * The order figures of customers (SG-04): one GROUP BY per batch, the last order by MAX(id) in a second query. Rows are
 * written only while segments or chains are on; they can always be rebuilt from the requests.
 */
final class CustomerStatsCalculator
{
    public const BATCH = 500;

    public function __construct(private readonly MarketingFeatures $features) {}

    /**
     * @param  list<int>  $customerIds  at most {@see self::BATCH}
     * @return int rows written
     */
    public function calculate(array $customerIds, bool $evenWhenOff = false): int
    {
        // `$evenWhenOff` is for the demo data (NF-125), which switches nothing on.
        if ($customerIds === [] || (! $evenWhenOff && ! $this->features->statsNeeded())) {
            return 0;
        }

        $ids = Customer::query()->whereKey($customerIds)->whereNull('anonymized_at')->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $gone = array_values(array_diff($customerIds, $ids));

        if ($gone !== []) {
            CustomerStat::query()->whereIn('customer_id', $gone)->delete();
        }

        if ($ids === []) {
            return 0;
        }

        // Kopecks are computed and rounded by the database: no float arithmetic on money here.
        $figures = CountedOrders::constrain(DB::table('orders')->whereIn('orders.customer_id', $ids))
            ->groupBy('orders.customer_id')
            ->selectRaw('orders.customer_id as customer_id, count(*) as orders_count, '
                .'sum(round((coalesce(orders.total, 0) - orders.returned_amount) * 100)) as kopecks, '
                .'min('.CountedOrders::DATE.') as first_at, max('.CountedOrders::DATE.') as last_at, max(orders.id) as last_id')
            ->get()
            ->keyBy('customer_id');

        $channels = $figures->isEmpty()
            ? collect()
            : DB::table('orders')->whereIn('id', $figures->pluck('last_id')->all())->pluck('channel', 'id');

        $now = now();
        $rows = [];

        foreach ($ids as $id) {
            $figure = $figures->get($id);
            $rows[] = [
                'customer_id' => $id,
                'orders_count' => (int) ($figure->orders_count ?? 0),
                'orders_total' => max(0, $figure === null ? Money::fromRubles('0') : (int) $figure->kopecks),
                'first_order_at' => $figure?->first_at,
                'last_order_at' => $figure?->last_at,
                'last_order_id' => $figure === null ? null : (int) $figure->last_id,
                'last_channel' => $figure === null ? null : $channels->get($figure->last_id),
                'calculated_at' => $now,
            ];
        }

        CustomerStat::query()->upsert($rows, ['customer_id'], [
            'orders_count', 'orders_total', 'first_order_at', 'last_order_at', 'last_order_id', 'last_channel', 'calculated_at',
        ]);

        return count($rows);
    }

    /**
     * The next batch of all customers after the id.
     *
     * @return list<int>
     */
    public function allIds(int $afterId): array
    {
        return Customer::query()->where('id', '>', $afterId)->orderBy('id')->limit(self::BATCH)->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * The next batch of customers whose requests changed since the moment (SG-06), soft-deleted requests included. A
     * request removed from the table for good leaves no trace here: the figures of its customer stay until a full
     * recalculation or the next change of another of their requests.
     *
     * @return list<int>
     */
    public function changedIds(string $since, int $afterId): array
    {
        return DB::table('orders')
            ->where('updated_at', '>=', $since)
            ->whereNotNull('customer_id')
            ->where('customer_id', '>', $afterId)
            ->distinct()
            ->orderBy('customer_id')
            ->limit(self::BATCH)
            ->pluck('customer_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }
}
