<?php

declare(strict_types=1);

namespace App\Services\Loyalty;

use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\LoyaltyTransaction;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * LP-28: «Баллы» of the cabinet. Only the signed-in customer's own account; the comments of the staff are never read.
 */
final class LoyaltyCabinet
{
    public const PER_PAGE = 20;

    public function __construct(
        private readonly LoyaltyFeatures $features,
        private readonly LoyaltyPayments $payments,
    ) {}

    /**
     * The figures of the menu entry and the page, or null when the customer has no such page: points off, or a group
     * that does not take part and an empty account.
     *
     * @return array{exists: bool, balance: int, pending: int, debt: int}|null
     */
    public function summary(Customer $customer, CustomerGroup $group): ?array
    {
        if (! $this->features->enabled()) {
            return null;
        }

        $view = $this->payments->view($customer->id);

        return LoyaltyFeatures::multiplier($group) > 0 || $view['balance'] + $view['pending'] + $view['debt'] > 0 ? $view : null;
    }

    /**
     * The next day waiting points become available and the next day points burn, with their sums (one query).
     *
     * @return array{pending_at: CarbonInterface|null, expires_at: CarbonInterface|null, expires: int}
     */
    public function dates(Customer $customer): array
    {
        $now = now()->format('Y-m-d H:i:s');
        $open = fn () => DB::table('loyalty_lots as l')->whereColumn('l.customer_id', 'c.id')->whereNull('l.closed_at');
        $expiry = fn () => $open()->where('l.expires_at', '>=', $now);
        $first = $expiry()->selectRaw('min(l.expires_at)');

        $row = DB::table('customers as c')->where('c.id', $customer->id)
            ->selectSub($open()->whereNull('l.activated_at')->where('l.available_at', '>', $now)->selectRaw('min(l.available_at)'), 'pending_at')
            ->selectSub($first, 'expires_at')
            // The points of that day, whatever their time.
            ->selectSub($expiry()->whereRaw('substr(l.expires_at, 1, 10) = substr(('.$first->toSql().'), 1, 10)', $first->getBindings())->selectRaw('coalesce(sum(l.remaining), 0)'), 'expires')
            ->first();

        $date = fn (mixed $value): ?CarbonInterface => $value === null ? null : CarbonImmutable::parse((string) $value);

        return ['pending_at' => $date($row->pending_at ?? null), 'expires_at' => $date($row->expires_at ?? null), 'expires' => (int) ($row->expires ?? 0)];
    }

    /**
     * The journal of the customer with the numbers of the customer's own orders (two queries).
     *
     * @return LengthAwarePaginator<int, LoyaltyTransaction>
     */
    public function history(Customer $customer): LengthAwarePaginator
    {
        return LoyaltyTransaction::query()
            ->where('loyalty_transactions.customer_id', $customer->id)
            ->leftJoin('orders', fn ($join) => $join->on('orders.id', '=', 'loyalty_transactions.order_id')
                ->where('orders.customer_id', '=', $customer->id)->whereNull('orders.deleted_at'))
            ->leftJoin('loyalty_lots', 'loyalty_lots.id', '=', 'loyalty_transactions.lot_id')
            ->orderByDesc('loyalty_transactions.id')
            // Never the comment of the staff (LP-28).
            ->select([
                'loyalty_transactions.id', 'loyalty_transactions.customer_id', 'loyalty_transactions.kind', 'loyalty_transactions.points', 'loyalty_transactions.created_at',
                'orders.uuid as order_uuid', 'orders.number as order_number', 'loyalty_lots.available_at as lot_available_at', 'loyalty_lots.expires_at as lot_expires_at',
            ])
            ->paginate(self::PER_PAGE);
    }
}
