<?php

declare(strict_types=1);

namespace App\Enums;

use App\Services\Integrations\Api\ApiFeatures;

/**
 * SJ-04: why a stock or reserved figure changed (`stock_movements.reason`, varchar 24). The list is closed.
 */
enum StockMovementReason: string
{
    case OrderCreated = 'order_created';
    case OrderCancelled = 'order_cancelled';
    case OrderEdited = 'order_edited';
    case OrderDeleted = 'order_deleted';
    case ReservationHeld = 'reservation_held';
    case ReservationReleased = 'reservation_released';
    case ReservationExpired = 'reservation_expired';
    case ReservationCompleted = 'reservation_completed';
    case Manual = 'manual';
    case Bulk = 'bulk';
    case Initial = 'initial';
    case Import = 'import';
    case Adjustment = 'adjustment';
    case Receiving = 'receiving';
    case ReceivingCancelled = 'receiving_cancelled';
    case Stocktaking = 'stocktaking';
    case CustomerReturn = 'return';
    case ReturnCancelled = 'return_cancelled';
    case VariantsChanged = 'variants_changed';
    /** API-07 (stage 36): a stock write of the API. */
    case Api = 'api';

    public function label(): string
    {
        return __('stock_journal.reasons.'.$this->value);
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            // Offered once the API was switched on, so the filters look as before until then (NF-173).
            if ($case !== self::Api || app(ApiFeatures::class)->seen()) {
                $options[$case->value] = $case->label();
            }
        }

        return $options;
    }
}
