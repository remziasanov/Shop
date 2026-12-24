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
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
