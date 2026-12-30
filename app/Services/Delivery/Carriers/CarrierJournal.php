<?php

declare(strict_types=1);

namespace App\Services\Delivery\Carriers;

use App\Enums\CarrierCode;
use App\Enums\DeliveryFailureKind;
use App\Enums\DeliveryRequestOperation;
use App\Enums\DeliveryRequestOutcome;
use App\Models\DeliveryRequest;
use Illuminate\Support\Facades\Log;
use Throwable;

/** DL-14: one row per request, never a body, an address, a number or a key. A failing journal never breaks the caller. */
final class CarrierJournal
{
    public function record(
        CarrierCode|string $carrier,
        DeliveryRequestOperation $operation,
        DeliveryRequestOutcome $outcome,
        ?DeliveryFailureKind $failure = null,
        ?int $status = null,
        int $durationMs = 0,
        ?JournalSubject $about = null,
        int $unknownCodes = 0,
    ): void {
        $carrier = $carrier instanceof CarrierCode ? $carrier->value : $carrier;

        try {
            DeliveryRequest::query()->create([
                'carrier' => $carrier,
                'operation' => $operation,
                'outcome' => $outcome,
                'failure_kind' => $failure,
                'http_status' => $status,
                'duration_ms' => max(0, $durationMs),
                'order_id' => $about?->orderId,
                'shipment_id' => $about?->shipmentId,
                'unknown_codes' => min(65_535, max(0, $unknownCodes)),
            ]);
        } catch (Throwable $e) {
            Log::warning('Delivery request not journalled', ['carrier' => $carrier, 'operation' => $operation->value, 'exception' => $e::class]);
        }
    }
}
