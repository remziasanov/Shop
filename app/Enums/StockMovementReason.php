<?php

declare(strict_types=1);

namespace App\Enums;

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

    /**
     * Stage 36: values no code writes yet. The part of the stage that starts writing a value removes it here, so the
     * filters of the admin look as before until then (NF-173).
     */
    private const NOT_WRITTEN_YET = [self::Api];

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
            if (! in_array($case, self::NOT_WRITTEN_YET, true)) {
                $options[$case->value] = $case->label();
            }
        }

        return $options;
    }
}
