<?php

declare(strict_types=1);

namespace App\Enums;

/** SH-02: state of a shipment. */
enum ShipmentState: string
{
    case Draft = 'draft';
    case Requested = 'requested';
    case Registered = 'registered';
    case Failed = 'failed';
    case Unknown = 'unknown';
    case Cancelled = 'cancelled';

    /** SH-02: one of these at most per order. */
    public function isActive(): bool
    {
        return $this !== self::Failed && $this !== self::Cancelled;
    }

    /** @return list<string> */
    public static function activeValues(): array
    {
        return array_values(array_map(fn (self $s): string => $s->value, array_filter(self::cases(), fn (self $s): bool => $s->isActive())));
    }

    public function label(): string
    {
        return __('shipments.states.'.$this->value);
    }
}
