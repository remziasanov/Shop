<?php

declare(strict_types=1);

namespace App\Services\Integrations\Exchange;

use App\Models\Order;
use App\Settings\IntegrationSettings;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * IX-08: which requests an order export holds, in keyset order (updated_at, id) after a position. A request of the
 * chosen types and statuses, plus every request that was exported before, whatever became of it (cancelled, deleted):
 * otherwise the accounting program would never learn about it.
 *
 * @phpstan-type Position array{0: string, 1: int}
 */
final class ExchangeOrdersSelection
{
    /** The window ends a minute ago, so a transaction committed after its `updated_at` cannot slip behind (API-06). */
    public const LAG_SECONDS = 60;

    /**
     * @param  Position|null  $after
     * @return Builder<Order>
     */
    public function query(?array $after, CarbonInterface $until): Builder
    {
        $settings = app(IntegrationSettings::class);
        $types = $settings->exchange_orders_types;
        $statuses = $settings->exchange_orders_statuses;

        return Order::withTrashed()
            ->where(function (Builder $query) use ($types, $statuses): void {
                $query->whereNotNull('orders.exchange_exported_at')
                    ->orWhere(fn (Builder $new) => $new->whereNull('orders.deleted_at')
                        ->whereIn('orders.type', $types)->whereIn('orders.status', $statuses));
            })
            ->where('orders.updated_at', '<=', $until->format('Y-m-d H:i:s'))
            ->when($after !== null, fn (Builder $query) => $query->where(fn (Builder $next) => self::after($next, $after)))
            ->orderBy('orders.updated_at')
            ->orderBy('orders.id');
    }

    /**
     * The keyset condition of the export: requests after the position. {@see ExchangeOpenOrders} asks the same question.
     *
     * @param  Builder<Order>|QueryBuilder  $query  a nested `where` of its own
     * @param  Position  $position
     */
    public static function after(Builder|QueryBuilder $query, array $position): void
    {
        $query->where('orders.updated_at', '>', $position[0])
            ->orWhere(fn (Builder|QueryBuilder $same) => $same->where('orders.updated_at', $position[0])->where('orders.id', '>', $position[1]));
    }

    public function until(): CarbonInterface
    {
        return now()->subSeconds(self::LAG_SECONDS);
    }
}
