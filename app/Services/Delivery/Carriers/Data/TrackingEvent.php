<?php

declare(strict_types=1);

namespace App\Services\Delivery\Carriers\Data;

use App\Enums\DeliveryState;
use DateTimeImmutable;

/** TK-02: one event of a shipment; `state` is the unified state the driver mapped its code to. */
final readonly class TrackingEvent
{
    public function __construct(
        public string $code,
        public DeliveryState $state,
        public DateTimeImmutable $happenedAt,
        public ?string $text = null,
        public ?string $place = null,
    ) {}
}
