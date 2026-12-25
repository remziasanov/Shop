<?php

declare(strict_types=1);

namespace App\Services\Returns;

use App\Enums\StockDocumentStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Throwable;

/**
 * The conditions of the list of returns, shared by the admin table and the export (RT-21, RT-23).
 */
final class ReturnQuery
{
    /**
     * @template TBuilder of Builder
     *
     * @param  TBuilder  $query
     * @param  array<string, mixed>  $params  `status`, `reason`, `from`, `until` (Y-m-d), `unpaid`
     * @return TBuilder
     */
    public static function apply(Builder $query, array $params): Builder
    {
        foreach (['status', 'reason'] as $column) {
            if (is_string($params[$column] ?? null) && $params[$column] !== '') {
                $query->where('order_returns.'.$column, $params[$column]);
            }
        }

        if (($from = self::date($params['from'] ?? null)) !== null) {
            $query->where('order_returns.created_at', '>=', $from->startOfDay());
        }

        if (($until = self::date($params['until'] ?? null)) !== null) {
            $query->where('order_returns.created_at', '<=', $until->endOfDay());
        }

        if (($params['unpaid'] ?? false) === true) {
            self::unpaid($query);
        }

        return $query;
    }

    /**
     * RT-13 «деньги не возвращены»: a posted return with money to give back and no refund that is not voided.
     *
     * @param  Builder<*>|QueryBuilder  $query  on `order_returns`
     */
    public static function unpaid(Builder|QueryBuilder $query): void
    {
        $query->where('order_returns.status', StockDocumentStatus::Posted->value)
            ->where('order_returns.refund_amount', '>', 0)
            ->whereNotExists(function (QueryBuilder $payment): void {
                $payment->from('order_payments')->whereColumn('order_payments.id', 'order_returns.refund_payment_id')->whereNull('order_payments.voided_at');
            });
    }

    private static function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
