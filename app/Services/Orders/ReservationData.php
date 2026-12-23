<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Enums\OrderChannel;
use App\Services\Analytics\TrafficSource;
use Carbon\CarbonInterface;

/**
 * Reservation form (SF-50). `desiredDate` must not be later than the reservation term.
 */
final readonly class ReservationData
{
    public function __construct(
        public int $qty,
        public string $name,
        public string $phone,
        public ?string $email,
        public ?CarbonInterface $desiredDate,
        public ?string $comment,
        public bool $consent,
        public string $ip,
        public ?string $userAgent = null,
        /** AG-11: the «Мне исполнилось N лет» checkbox. */
        public bool $ageConfirmed = false,
        /** PM-24: the promo link of the `shop_pl` cookie (last click). */
        public ?int $promoLinkId = null,
        /** TM-14: where the request came from (decided by OrderChannelResolver). */
        public OrderChannel $channel = OrderChannel::Web,
        /** AN-16: the traffic source of the first visit. */
        public ?TrafficSource $source = null,
    ) {}
}
