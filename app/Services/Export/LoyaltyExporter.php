<?php

declare(strict_types=1);

namespace App\Services\Export;

use App\Models\LoyaltyTransaction;
use App\Services\Reports\ReportPeriod;
use Illuminate\Database\Eloquent\Builder;

/**
 * LP-33: the points operations of a period to .xlsx — the customer by id and e-mail, no comments of the staff.
 */
final class LoyaltyExporter
{
    public const CHUNK = 500;

    private const COLUMNS = ['date', 'operation', 'points', 'total_after', 'customer_id', 'email', 'order'];

    /**
     * @param  array<string, mixed>  $params  `from`, `to` (Y-m-d)
     */
    public function count(array $params): int
    {
        return $this->query($params)->count();
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function export(array $params, string $path): int
    {
        $book = new XlsxBook($path);
        $rows = 0;

        try {
            $book->sheet(__('loyalty.export.sheet'), [1 => 18, 2 => 30, 3 => 12, 4 => 12, 5 => 14, 6 => 30, 7 => 16]);
            $book->header(array_map(fn (string $key): string => __('loyalty.export.columns.'.$key), self::COLUMNS));

            $this->query($params)
                ->leftJoin('customers', 'customers.id', '=', 'loyalty_transactions.customer_id')
                ->leftJoin('orders', 'orders.id', '=', 'loyalty_transactions.order_id')
                // An expiry names no order itself: its lot does.
                ->leftJoin('loyalty_lots', 'loyalty_lots.id', '=', 'loyalty_transactions.lot_id')
                ->leftJoin('orders as lot_orders', 'lot_orders.id', '=', 'loyalty_lots.order_id')
                ->select(['loyalty_transactions.id', 'loyalty_transactions.kind', 'loyalty_transactions.points', 'loyalty_transactions.total_after',
                    'loyalty_transactions.customer_id', 'loyalty_transactions.created_at', 'customers.email as customer_email', 'orders.number as order_number', 'lot_orders.number as lot_order_number'])
                ->chunkById(self::CHUNK, function ($chunk) use ($book, &$rows): void {
                    foreach ($chunk as $row) {
                        $book->row([
                            $row->created_at->format('d.m.Y H:i'),
                            $row->kind->label(),
                            $row->points,
                            $row->total_after,
                            $row->customer_id,
                            CustomerOrdersExporter::safeText($row->getAttribute('customer_email')),
                            $row->getAttribute('order_number') ?? $row->getAttribute('lot_order_number'),
                        ]);
                        $rows++;
                    }
                }, 'loyalty_transactions.id', 'id');
        } finally {
            $book->close();
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Builder<LoyaltyTransaction>
     */
    private function query(array $params): Builder
    {
        $period = ReportPeriod::make('custom', (string) ($params['from'] ?? ''), (string) ($params['to'] ?? ''));

        return LoyaltyTransaction::query()
            ->where('loyalty_transactions.created_at', '>=', $period->from->startOfDay())
            ->where('loyalty_transactions.created_at', '<', $period->to->addDay()->startOfDay());
    }
}
