<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Enums\OrderChannel;
use App\Enums\OrderQuickFilter;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\ReturnState;
use App\Models\Order;
use App\Services\B2b\Credit\CreditDebt;
use App\Services\Returns\ReturnQuery;
use App\Services\Tags\TagFeatures;
use App\Settings\OrderDeskSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Throwable;

/**
 * Single source of the request list conditions (OR-02): the admin table, its tabs and the Excel export (EX-02)
 * all build their queries from the same serializable parameter array.
 *
 * Parameters (all optional): `tab` and `type` (order|reservation|inquiry, both apply), `status`,
 * `created_from` / `created_until` (Y-m-d, inclusive), `delivery_method` (snapshot name), `search`, `reserved_via_cart` (true: only reservations made from the cart, MR-12), `source` (`utm_source`) and
 * `campaign` (`utm_campaign`, exact), AN-18, `return_state`, `payment_status` (list, PS-06), `has_tracking` (yes|no, TR-07), `manager_id`
 * (a user id; «Мои» is resolved by the caller, RP-12) `quick` ({@see OrderQuickFilter}, RP-19) and `phone_verified`.
 *
 * @phpstan-type Params array{tab?: string|null, type?: string|null, status?: string|null, created_from?: string|null, created_until?: string|null, delivery_method?: string|null, search?: string|null, reserved_via_cart?: bool|null, channel?: string|null, source?: string|null, campaign?: string|null, payment_status?: array<mixed>|null, has_tracking?: mixed, manager_id?: mixed, quick?: mixed, phone_verified?: bool|int|string|null, return_state?: mixed, tag_ids?: mixed, credit?: bool|null, credit_overdue?: bool|null, credit_account_id?: mixed}
 */
final class OrderQuery
{
    /**
     * @param  Builder<Order>  $query
     * @param  Params  $params
     * @return Builder<Order>
     */
    public static function apply(Builder $query, array $params): Builder
    {
        // Filter state comes from a client: every parameter but the two lists is a scalar or nothing.
        $params = array_filter($params, fn (mixed $value, string $key): bool => in_array($key, ['payment_status', 'tag_ids'], true) || is_scalar($value), ARRAY_FILTER_USE_BOTH);

        foreach (['tab', 'type'] as $key) {
            $type = filled($params[$key] ?? null) ? OrderType::tryFrom((string) $params[$key]) : null;

            if ($type !== null) {
                $query->where('orders.type', $type->value);
            }
        }

        $status = filled($params['status'] ?? null) ? OrderStatus::tryFrom((string) $params['status']) : null;

        if ($status !== null) {
            $query->where('orders.status', $status->value);
        }

        if (($from = self::date($params['created_from'] ?? null)) !== null) {
            $query->where('orders.created_at', '>=', $from->startOfDay());
        }

        if (($until = self::date($params['created_until'] ?? null)) !== null) {
            $query->where('orders.created_at', '<=', $until->endOfDay());
        }

        // MR-12: reservations made from the cart.
        if (($params['reserved_via_cart'] ?? false) === true) {
            $query->where('orders.reserved_via_cart', true);
        }

        // PV: «Телефон подтверждён», yes or no.
        if (in_array($params['phone_verified'] ?? null, ['0', '1', 0, 1, true, false], true)) {
            $query->where('orders.phone_verified', (bool) (int) $params['phone_verified']);
        }

        // TM-14: only a known channel filters; anything else is ignored like an empty value.
        if (filled($params['channel'] ?? null) && OrderChannel::tryFrom((string) $params['channel']) !== null) {
            $query->where('orders.channel', (string) $params['channel']);
        }

        // AN-18: the traffic source (the index of AN-16) and the campaign, both exact.
        foreach (['source' => 'orders.utm_source', 'campaign' => 'orders.utm_campaign'] as $key => $column) {
            if (filled($params[$key] ?? null)) {
                $query->where($column, (string) $params[$key]);
            }
        }

        if (filled($params['delivery_method'] ?? null)) {
            $query->where('orders.delivery_method', (string) $params['delivery_method']);
        }

        // PS-06: several statuses; inquiries carry no mark.
        $payments = array_values(array_filter(
            (array) ($params['payment_status'] ?? []),
            // The values come from the filter state of a client: anything but a known string is ignored.
            fn (mixed $value): bool => is_string($value) && PaymentStatus::tryFrom($value) !== null,
        ));

        if ($payments !== []) {
            $query->whereIn('orders.payment_status', $payments)->where('orders.type', '!=', OrderType::Inquiry->value);
        }

        // TR-07: «Трек-номер: есть / нет».
        match ($params['has_tracking'] ?? null) {
            'yes' => $query->whereNotNull('orders.tracking_number'),
            'no' => $query->whereNull('orders.tracking_number'),
            default => null,
        };

        // AR-02: the «Метки» filter, any of the chosen tags.
        if (is_array($params['tag_ids'] ?? null) && $params['tag_ids'] !== [] && app(TagFeatures::class)->enabled()) {
            $tagIds = array_map(intval(...), $params['tag_ids']);
            $query->whereHas('tags', fn (Builder $tags): Builder => $tags->whereKey($tagIds));
        }

        // CR-08: the orders with deferred payment, the overdue ones and those of one account.
        if (($params['credit'] ?? false) === true) {
            $query->whereNotNull('orders.credit_account_id');
        }

        if (($params['credit_overdue'] ?? false) === true) {
            CreditDebt::overdue($query);
        }

        if (ctype_digit((string) ($params['credit_account_id'] ?? ''))) {
            $query->where('orders.credit_account_id', (int) $params['credit_account_id']);
        }

        // RP-12: only a real id; anything else is ignored.
        $manager = $params['manager_id'] ?? null;

        if ((is_int($manager) || is_string($manager)) && ctype_digit((string) $manager)) {
            $query->where('orders.manager_id', (int) $manager);
        }

        $quick = $params['quick'] ?? null;

        match (is_string($quick) ? OrderQuickFilter::tryFrom($quick) : null) {
            OrderQuickFilter::ExpiringToday => $query->where('orders.type', OrderType::Reservation->value)
                ->whereIn('orders.status', [OrderStatus::New->value, OrderStatus::Reserved->value])
                ->whereBetween('orders.reserved_until', [now()->startOfDay(), now()->endOfDay()]),
            OrderQuickFilter::AwaitingPayment => $query->where('orders.type', OrderType::Order->value)
                ->whereNotIn('orders.status', [OrderStatus::Cancelled->value, OrderStatus::Completed->value])
                ->whereIn('orders.payment_status', [PaymentStatus::Unpaid->value, PaymentStatus::Partial->value])
                ->where('orders.total', '>', 0),
            OrderQuickFilter::PaidNotShipped => $query->where('orders.type', OrderType::Order->value)
                ->whereIn('orders.status', [OrderStatus::New->value, OrderStatus::Confirmed->value, OrderStatus::Ready->value])
                ->where('orders.payment_status', PaymentStatus::Paid->value),
            OrderQuickFilter::ShippedNoTracking => $query->where('orders.type', OrderType::Order->value)
                ->where('orders.status', OrderStatus::Shipped->value)
                ->whereNull('orders.tracking_number'),
            OrderQuickFilter::ReturnsUnpaid => $query->where('orders.return_state', '!=', ReturnState::None->value)
                ->whereExists(function (QueryBuilder $returns): void {
                    ReturnQuery::unpaid($returns->from('order_returns')->whereColumn('order_returns.order_id', 'orders.id'));
                }),
            null => null,
        };

        // RT-21: «Возврат: нет / частичный / полный».
        $state = filled($params['return_state'] ?? null) ? ReturnState::tryFrom((string) $params['return_state']) : null;

        if ($state !== null) {
            $query->where('orders.return_state', $state->value);
        }

        if (filled($params['search'] ?? null)) {
            self::search($query, (string) $params['search']);
        }

        return $query;
    }

    /**
     * Search by number, customer name, email and phone. A phone is matched by digits, so «8 (900) 123-45-67»,
     * «+7 900 1234567» and «9001234567» find the same stored «+79001234567».
     *
     * @param  Builder<Order>  $query
     * @param  bool  $numberAndPhoneOnly  global search (AD-04) looks only at the number and phone
     */
    public static function search(Builder $query, string $term, bool $numberAndPhoneOnly = false): void
    {
        $term = trim(str_replace(['\\', '%', '_'], '', $term));

        if ($term === '') {
            return;
        }

        $like = '%'.$term.'%';
        $phone = self::phoneDigits($term);

        // TR-04: an exact tracking number, while the feature is on.
        $tracking = ShippingCarriers::normalizeNumber($term);
        $tracking = ! $numberAndPhoneOnly && preg_match(ShippingCarriers::NUMBER_PATTERN, $tracking) === 1
            && app(OrderDeskSettings::class)->tracking_enabled ? $tracking : null;

        $query->where(function (Builder $query) use ($like, $phone, $numberAndPhoneOnly, $tracking): void {
            $query->where('orders.number', 'like', $like);

            if ($tracking !== null) {
                $query->orWhere('orders.tracking_number', $tracking);
            }

            if (! $numberAndPhoneOnly) {
                $query->orWhere('orders.customer_name', 'like', $like)
                    ->orWhere('orders.customer_email', 'like', $like);
            }

            if ($phone !== null) {
                $query->orWhere('orders.customer_phone', 'like', '%'.$phone.'%');
            }
        });
    }

    /**
     * Digits to look for inside a stored «+7XXXXXXXXXX»: the country prefix typed as 7 or 8 is dropped.
     */
    public static function phoneDigits(string $term): ?string
    {
        $digits = preg_replace('/\D+/', '', $term) ?? '';

        if (strlen($digits) === 11 && in_array($digits[0], ['7', '8'], true)) {
            $digits = substr($digits, 1);
        } elseif (preg_match('/^\s*\+?[78][\s(\-]/', $term) === 1 && strlen($digits) > 1) {
            $digits = substr($digits, 1);
        }

        return strlen($digits) >= 3 ? $digits : null;
    }

    private static function date(?string $value): ?CarbonImmutable
    {
        if (! filled($value)) {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
