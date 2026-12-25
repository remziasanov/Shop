<?php

declare(strict_types=1);

namespace App\Services\Discounts;

use App\Models\DiscountRule;
use App\Services\Reports\SalesReportBuilder;
use App\Settings\OrderDeskSettings;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * DS-21: statistics of a rule from `order_discounts` and `orders` (index `order_discounts(discount_rule_id, order_id)`),
 * counting the requests RP-02 counts as sales. Money is integer kopecks.
 */
final class DiscountRuleStats
{
    public function __construct(private readonly OrderDeskSettings $settings) {}

    /**
     * @return array{orders: int, discount: int, revenue: int, average_check: int}
     */
    public function summary(DiscountRule $rule, ?CarbonInterface $from = null, ?CarbonInterface $to = null): array
    {
        $row = $this->query($from, $to)->where('order_discounts.discount_rule_id', $rule->id)
            ->selectRaw('count(distinct orders.id) as orders, coalesce(sum(order_discounts.amount), 0) as discount, coalesce(sum(orders.total), 0) as revenue')
            ->first();

        $orders = (int) ($row->orders ?? 0);
        $revenue = $this->money($row->revenue ?? 0);

        return [
            'orders' => $orders,
            'discount' => $this->money($row->discount ?? 0),
            'revenue' => $revenue,
            'average_check' => $orders === 0 ? 0 : intdiv($revenue, $orders),
        ];
    }

    /**
     * @return list<array{day: string, orders: int, discount: int, revenue: int}> oldest first
     */
    public function perDay(DiscountRule $rule, ?CarbonInterface $from = null, ?CarbonInterface $to = null): array
    {
        return $this->query($from, $to)->where('order_discounts.discount_rule_id', $rule->id)
            ->selectRaw('date(orders.created_at) as day, count(distinct orders.id) as orders, sum(order_discounts.amount) as discount, sum(orders.total) as revenue')
            ->groupByRaw('date(orders.created_at)')
            ->orderByRaw('date(orders.created_at)')
            ->get()
            ->map(fn (object $row): array => [
                'day' => (string) $row->day,
                'orders' => (int) $row->orders,
                'discount' => $this->money($row->discount),
                'revenue' => $this->money($row->revenue),
            ])
            ->values()
            ->all();
    }

    /**
     * Orders and discount of several rules since a day: the list columns (one query).
     *
     * @param  list<int>  $ruleIds
     * @return array<int, array{orders: int, discount: int, units?: int}> units: BT-11, pairs of «together» rules
     */
    public function since(array $ruleIds, CarbonInterface $from): array
    {
        $stats = [];
        $rows = $this->query($from, null)->whereIn('order_discounts.discount_rule_id', $ruleIds)
            ->selectRaw('order_discounts.discount_rule_id as rule_id, count(distinct orders.id) as orders, sum(order_discounts.amount) as discount, sum(order_discounts.units) as units')
            ->groupBy('order_discounts.discount_rule_id')
            ->get();

        foreach ($rows as $row) {
            $stats[(int) $row->rule_id] = ['orders' => (int) $row->orders, 'discount' => $this->money($row->discount), ...($row->units === null ? [] : ['units' => (int) $row->units])];
        }

        return $stats;
    }

    private function query(?CarbonInterface $from, ?CarbonInterface $to): Builder
    {
        $query = DB::table('order_discounts')
            ->join('orders', 'orders.id', '=', 'order_discounts.order_id')
            ->where('order_discounts.amount', '>', 0);
        SalesReportBuilder::whereSale($query, $this->settings->report_sale_mode);

        if ($from !== null) {
            $query->where('orders.created_at', '>=', $from->copy()->startOfDay());
        }

        if ($to !== null) {
            $query->where('orders.created_at', '<=', $to->copy()->endOfDay());
        }

        return $query;
    }

    private function money(mixed $value): int
    {
        // SQLite returns a float sum, MySQL a decimal string.
        return Money::fromRubles(is_float($value) || is_int($value) || is_string($value) ? $value : 0);
    }
}
