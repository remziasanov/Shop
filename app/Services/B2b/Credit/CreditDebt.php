<?php

declare(strict_types=1);

namespace App\Services\B2b\Credit;

use App\Enums\OrderStatus;
use App\Services\Pricing\ContractPrices;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * CR-03: the debt of an order is the same «к оплате» as the «Оплата» block,
 * max(0, total − returned − certificate − paid) ({@see PaymentSummary::remaining()}), counted here in SQL in kopecks.
 * One aggregate query per account; no GREATEST, so that SQLite and MySQL 5.7 agree.
 */
final class CreditDebt
{
    /** «К оплате» of one row of `orders` in kopecks; may be negative (an overpaid order). */
    public const DUE = 'ROUND((COALESCE(orders.total, 0) - COALESCE(orders.returned_amount, 0) - COALESCE(orders.certificate_amount, 0) - COALESCE(orders.paid_amount, 0)) * 100)';

    /**
     * `$locking` reads the latest committed rows inside a transaction that holds the account row: a plain read would use
     * the snapshot of the transaction, which may predate the order of a concurrent checkout (CR-04).
     */
    public function figures(int $accountId, ?int $excludeOrderId = null, bool $locking = false): CreditFigures
    {
        $query = $this->orders()->where('orders.credit_account_id', $accountId)
            ->when($excludeOrderId !== null, fn (Builder $q) => $q->where('orders.id', '!=', $excludeOrderId))
            ->selectRaw($this->sums(), [ContractPrices::today()]);

        if ($locking) {
            $query->sharedLock();
        }

        $row = $query->first();

        return new CreditFigures(self::kopecks($row->debt ?? 0), self::kopecks($row->overdue ?? 0));
    }

    /**
     * An SQL sum of {@see DUE} as integer kopecks. The value is integer-valued, as every row is rounded in SQL; MySQL
     * gives «400030» or «400030.0000», SQLite an int or a float, so only the integer part of the text is read.
     */
    public static function kopecks(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }

        $text = is_float($value) ? sprintf('%.0F', $value) : (string) $value;

        return (int) explode('.', $text, 2)[0];
    }

    /**
     * Debt and overdue debt per account, for the list «Задолженность» and the digest.
     */
    public function perAccount(): Builder
    {
        return $this->orders()->whereNotNull('orders.credit_account_id')->groupBy('orders.credit_account_id')
            ->select('orders.credit_account_id')->selectRaw($this->sums(), [ContractPrices::today()]);
    }

    /**
     * Orders that still have something to pay.
     *
     * @template TBuilder of Builder|EloquentBuilder<\App\Models\Order>
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public static function unpaid(Builder|EloquentBuilder $query): Builder|EloquentBuilder
    {
        $query->whereRaw(self::DUE.' > 0');

        return $query;
    }

    /**
     * Overdue (CR-05): the due date has passed and something is still to pay.
     *
     * @template TBuilder of Builder|EloquentBuilder<\App\Models\Order>
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public static function overdue(Builder|EloquentBuilder $query): Builder|EloquentBuilder
    {
        $query->whereNotNull('orders.credit_account_id')->where('orders.status', '!=', OrderStatus::Cancelled->value)
            ->where('orders.payment_due_at', '<', ContractPrices::today())->whereRaw(self::DUE.' > 0');

        return $query;
    }

    private function orders(): Builder
    {
        return DB::table('orders')->whereNull('orders.deleted_at')->where('orders.status', '!=', OrderStatus::Cancelled->value);
    }

    private function sums(): string
    {
        $due = self::DUE;

        return "COALESCE(SUM(CASE WHEN {$due} > 0 THEN {$due} ELSE 0 END), 0) AS debt, "
            ."COALESCE(SUM(CASE WHEN {$due} > 0 AND orders.payment_due_at < ? THEN {$due} ELSE 0 END), 0) AS overdue";
    }
}
