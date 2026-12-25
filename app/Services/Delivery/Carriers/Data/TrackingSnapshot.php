<?php

declare(strict_types=1);

namespace App\Services\Delivery\Carriers\Data;

use DateTimeImmutable;

/** TK-02: the events of one shipment, found by the reference it was asked for. */
final readonly class TrackingSnapshot
{
    /**
     * @param  list<TrackingEvent>  $events
     */
    public function __construct(
        public ShipmentRef $shipment,
        public array $events,
        public ?DateTimeImmutable $storageUntil = null,
    ) {}
}
