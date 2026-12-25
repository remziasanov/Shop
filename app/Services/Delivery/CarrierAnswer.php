<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Enums\CarrierAnswerStatus;
use App\Services\Delivery\Carriers\Data\CarrierQuote;

/** What one service answered for one destination and parcel. */
final readonly class CarrierAnswer
{
    /**
     * @param  list<CarrierQuote>  $quotes
     */
    public function __construct(
        public CarrierAnswerStatus $status,
        public array $quotes = [],
        public ?string $carrierCityCode = null,
    ) {}
}
