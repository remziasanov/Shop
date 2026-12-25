<?php

declare(strict_types=1);

namespace App\Services\Segments;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\ReturnState;
use Illuminate\Database\Query\Builder;

/**
 * What «a order» means in segments and chains (SG-03): an order in «Выполнен» or a reservation in «Выкуплен», not fully
 * returned and not deleted. Its date is {@see self::DATE}: requests completed before `completed_at` existed have none.
 * «Выкуплен» of a reservation is `OrderStatus::Completed` too.
 */
final class CountedOrders
{
    /**
     * The date of a counted request: `completed_at`, else the last change to «Выполнен» / «Выкуплен» in the status
     * history, else the day the request was made. The subquery runs only for rows without `completed_at` and reads the
     * history by the index of `order_id`.
     */
    public const DATE = 'coalesce(orders.completed_at, '
        .'(select max(order_status_history.created_at) from order_status_history where order_status_history.order_id = orders.id '
        ."and order_status_history.to_status = '".OrderStatus::Completed->value."'), "
        .'orders.created_at)';

    public static function constrain(Builder $query): Builder
    {
        return $query
            ->whereIn('orders.type', [OrderType::Order->value, OrderType::Reservation->value])
            ->where('orders.status', OrderStatus::Completed->value)
            ->where('orders.return_state', '!=', ReturnState::Full->value)
            ->whereNull('orders.deleted_at');
    }
}
