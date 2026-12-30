<?php

declare(strict_types=1);

namespace App\Services\Delivery\Carriers;

/** DL-14: what a request to a service is about, for the journal; identifiers only. */
final readonly class JournalSubject
{
    public function __construct(
        public ?int $orderId = null,
        public ?int $shipmentId = null,
    ) {}
}
