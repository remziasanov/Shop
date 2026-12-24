<?php

declare(strict_types=1);

namespace App\Services\Stock;

use App\Enums\StockMovementReason;
use App\Models\StockMovement;

/**
 * SJ-14: «За 30 дней: приход +N, расход −M, корректировки ±K» of a card (or of one of its variants), one query with
 * GROUP BY reason over the (product_id, id) index.
 */
final class StockMovementSummary
{
    public const DAYS = 30;

    private const INCOMING = [
        StockMovementReason::Receiving, StockMovementReason::CustomerReturn,
        StockMovementReason::OrderCancelled, StockMovementReason::OrderDeleted,
    ];

    private const OUTGOING = [
        StockMovementReason::OrderCreated, StockMovementReason::ReservationCompleted,
        StockMovementReason::ReceivingCancelled, StockMovementReason::ReturnCancelled,
    ];

    /**
     * @return array{incoming: int, outgoing: int, corrections: int} signed sums of `stock_delta`
     */
    public function forProduct(int $productId, ?int $variantId = null): array
    {
        $rows = StockMovement::query()
            ->where('product_id', $productId)
            ->when($variantId !== null, fn ($query) => $query->where('variant_id', $variantId))
            ->where('created_at', '>=', now()->subDays(self::DAYS))
            ->groupBy('reason')
            ->toBase()
            ->selectRaw('reason, sum(stock_delta) as delta')
            ->get();

        $result = ['incoming' => 0, 'outgoing' => 0, 'corrections' => 0];
        $incoming = array_map(fn (StockMovementReason $reason): string => $reason->value, self::INCOMING);
        $outgoing = array_map(fn (StockMovementReason $reason): string => $reason->value, self::OUTGOING);

        foreach ($rows as $row) {
            $key = match (true) {
                in_array($row->reason, $incoming, true) => 'incoming',
                in_array($row->reason, $outgoing, true) => 'outgoing',
                default => 'corrections',
            };
            $result[$key] += (int) $row->delta;
        }

        return $result;
    }
}
