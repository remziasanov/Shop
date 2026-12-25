<?php

declare(strict_types=1);

namespace App\Services\Segments;

use App\Enums\MarketingChannel;
use App\Enums\SegmentConditionType;
use App\Models\Customer;
use App\Services\Catalog\CategoryTree;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The one builder of a segment (SG-05, SG-07): the preview count and the build use the same query. Column names and
 * operators come from the code, values are only bound parameters. No CTE, no window functions.
 */
final class SegmentQuery
{
    public function __construct(private readonly CategoryTree $tree) {}

    /**
     * The customers that match now, the base condition included.
     *
     * @return Builder<Customer>
     */
    public function customers(SegmentConditions $conditions, ?CarbonInterface $now = null): Builder
    {
        $now = CarbonImmutable::instance($now ?? now());
        $query = self::eligible(Customer::query());

        foreach ($conditions->items as $item) {
            $this->apply($query, $item, $now);
        }

        return $query;
    }

    /**
     * SG-05: blocked, anonymized, leaving and unconfirmed customers are in no segment.
     *
     * @param  Builder<Customer>  $query
     * @return Builder<Customer>
     */
    public static function eligible(Builder $query): Builder
    {
        return $query
            ->whereNotNull('customers.email_verified_at')
            ->where('customers.is_blocked', false)
            ->whereNull('customers.deletion_requested_at')
            ->whereNull('customers.anonymized_at');
    }

    /**
     * @param  Builder<Customer>  $query
     * @param  array<string, mixed>  $item
     */
    private function apply(Builder $query, array $item, CarbonImmutable $now): void
    {
        match (SegmentConditionType::from($item['type'])) {
            SegmentConditionType::Group => $query->whereIn('customers.customer_group_id', $item['group_ids']),
            SegmentConditionType::Registered => $this->registered($query, $item, $now),
            SegmentConditionType::OrdersCount => $this->stat($query, 'orders_count', $item),
            SegmentConditionType::OrdersTotal => $this->stat($query, 'orders_total', $item),
            SegmentConditionType::LastOrder => $query->whereExists(fn (QueryBuilder $stats) => $this->stats($stats)
                ->where('customer_stats.last_order_at', $item['mode'] === 'within' ? '>=' : '<', $now->subDays($item['days']))),
            SegmentConditionType::Channel => $query->whereExists(fn (QueryBuilder $stats) => $this->stats($stats)
                ->whereIn('customer_stats.last_channel', $item['channels'])),
            SegmentConditionType::BoughtCategory => $this->bought($query, 'products.category_id', $this->withSubcategories($item['category_ids']), $item, $now),
            SegmentConditionType::BoughtProduct => $this->bought($query, 'order_items.product_id', $item['product_ids'], $item, $now),
            SegmentConditionType::HasTelegram => $this->telegram($query, $item['value']),
            SegmentConditionType::Consent => $this->consent($query, $item['value']),
        };
    }

    /**
     * @param  Builder<Customer>  $query
     * @param  array<string, mixed>  $item
     */
    private function registered(Builder $query, array $item, CarbonImmutable $now): void
    {
        match ($item['mode']) {
            'within' => $query->where('customers.created_at', '>=', $now->subDays($item['days'])),
            'before' => $query->where('customers.created_at', '<', $now->subDays($item['days'])),
            default => $query
                ->where('customers.created_at', '>=', CarbonImmutable::parse($item['from'])->startOfDay())
                ->where('customers.created_at', '<=', CarbonImmutable::parse($item['to'])->endOfDay()),
        };
    }

    /**
     * A customer without a row of figures counts as zero.
     *
     * @param  Builder<Customer>  $query
     * @param  array<string, mixed>  $item
     */
    private function stat(Builder $query, string $column, array $item): void
    {
        $from = $item['from'] ?? 0;
        $to = $item['to'] ?? null;

        if ($from > 0) {
            $query->whereExists(function (QueryBuilder $stats) use ($column, $from, $to): void {
                $this->stats($stats)->where('customer_stats.'.$column, '>=', $from);

                if ($to !== null) {
                    $stats->where('customer_stats.'.$column, '<=', $to);
                }
            });
        } elseif ($to !== null) {
            $query->whereNotExists(fn (QueryBuilder $stats) => $this->stats($stats)->where('customer_stats.'.$column, '>', $to));
        }
    }

    private function stats(QueryBuilder $query): QueryBuilder
    {
        return $query->selectRaw('1')->from('customer_stats')->whereColumn('customer_stats.customer_id', 'customers.id');
    }

    /**
     * @param  Builder<Customer>  $query
     * @param  list<int>  $ids
     * @param  array<string, mixed>  $item
     */
    private function bought(Builder $query, string $column, array $ids, array $item, CarbonImmutable $now): void
    {
        $query->whereExists(function (QueryBuilder $orders) use ($column, $ids, $item, $now): void {
            $orders->selectRaw('1')->from('orders')
                ->join('order_items', 'order_items.order_id', '=', 'orders.id')
                ->whereColumn('orders.customer_id', 'customers.id');

            if ($column === 'products.category_id') {
                $orders->join('products', 'products.id', '=', 'order_items.product_id');
            }

            CountedOrders::constrain($orders)->whereIn($column, $ids);

            if (isset($item['days'])) {
                $orders->whereRaw(CountedOrders::DATE.' >= ?', [$now->subDays($item['days'])]);
            }
        });
    }

    /**
     * @param  Builder<Customer>  $query
     */
    private function telegram(Builder $query, bool $has): void
    {
        $query->whereExists(
            fn (QueryBuilder $accounts) => $accounts->selectRaw('1')->from('telegram_accounts')
                ->whereColumn('telegram_accounts.customer_id', 'customers.id')
                ->whereNotNull('telegram_accounts.chat_started_at'),
            not: ! $has,
        );
    }

    /**
     * @param  Builder<Customer>  $query
     */
    private function consent(Builder $query, string $value): void
    {
        $email = 'customers.'.SegmentConditions::consentColumn(MarketingChannel::Email);
        $telegram = 'customers.'.SegmentConditions::consentColumn(MarketingChannel::Telegram);

        match ($value) {
            'email' => $query->whereNotNull($email),
            'telegram' => $query->whereNotNull($telegram),
            'any' => $query->where(fn (Builder $either) => $either->whereNotNull($email)->orWhereNotNull($telegram)),
            default => $query->whereNull($email)->whereNull($telegram),
        };
    }

    /**
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function withSubcategories(array $ids): array
    {
        $all = [];

        foreach ($ids as $id) {
            $all = [...$all, ...$this->tree->descendantIds($id)];
        }

        return array_values(array_unique($all));
    }
}
