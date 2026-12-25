<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Enums\CarrierCode;
use App\Enums\DeliveryRequestOutcome;
use App\Models\DeliveryRequest;

/** DL-14: requests, share of failures and mean time per service for the last day. */
final class CarrierStats
{
    public function summary(): string
    {
        $rows = DeliveryRequest::query()->toBase()
            ->where('created_at', '>=', now()->subDay())
            ->groupBy('carrier')
            ->selectRaw('carrier, COUNT(*) as total, SUM(CASE WHEN outcome = ? THEN 1 ELSE 0 END) as failures, SUM(duration_ms) as duration', [DeliveryRequestOutcome::Failure->value])
            ->orderBy('carrier')
            ->get();

        if ($rows->isEmpty()) {
            return __('delivery_settings.journal.none');
        }

        return $rows->map(fn (object $row): string => __('delivery_settings.journal.line', [
            'carrier' => CarrierCode::tryFrom((string) $row->carrier)?->label() ?? (string) $row->carrier,
            'total' => (int) $row->total,
            'share' => intdiv((int) $row->failures * 100, max(1, (int) $row->total)),
            'time' => intdiv((int) $row->duration, max(1, (int) $row->total)),
        ]))->implode(' ');
    }
}
