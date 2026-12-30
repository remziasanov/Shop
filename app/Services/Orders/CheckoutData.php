<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Enums\CheckoutChoice;
use App\Enums\OrderChannel;
use App\Services\Analytics\TrafficSource;
use App\Services\Delivery\Destination;
use App\Services\Sales\CheckoutMethods;
use Carbon\CarbonInterface;

/**
 * Validated checkout form (SF-44). `deliveryKey` / `paymentKey` are keys from {@see CheckoutMethods}; they may be empty
 * when the checkout has no order part (a pure reservation needs neither, MR-06).
 */
final readonly class CheckoutData
{
    public function __construct(
        public string $name,
        public string $phone,
        public ?string $email,
        public string $deliveryKey,
        public ?string $address,
        public string $paymentKey,
        public ?string $comment,
        public bool $consent,
        public string $ip,
        public ?string $userAgent = null,
        /** AG-11: the «Мне исполнилось N лет» checkbox. */
        public bool $ageConfirmed = false,
        /** PM-24: the promo link of the `shop_pl` cookie (last click), checked by the service. */
        public ?int $promoLinkId = null,
        /** MR-04: where the `flexible` rows of the cart go. */
        public CheckoutChoice $choice = CheckoutChoice::Order,
        /** MR-06: the optional desired pickup date of the reservation part. */
        public ?CarbonInterface $desiredDate = null,
        /**
         * MR-02: the part of every cart row (cart item id => `order` / `reservation`) the customer saw on the checkout
         * page; null = not checked. A row that goes elsewhere on the server aborts the checkout.
         *
         * @var array<int, string>|null
         */
        public ?array $shownTargets = null,
        /** TM-14: where the request came from (decided by OrderChannelResolver). */
        public OrderChannel $channel = OrderChannel::Web,
        /** AN-16: the traffic source of the first visit. */
        public ?TrafficSource $source = null,
        /** DS-15: the total discount, automatic and promo (kopecks), the form showed; null = not compared. */
        public ?int $shownDiscount = null,
        /** RV-27: the «Напомнить оценить покупку» checkbox. */
        public bool $reviewRequest = false,
        /** DZ-08: region and city, needed by a zones method. */
        public ?Destination $destination = null,
        /** DZ-08: the delivery price the form showed (kopecks); null = none shown, which a method priced by address refuses. */
        public ?int $shownDeliveryPrice = null,
        /** PP-09: the chosen pickup point of a pickup method; checked on the server. */
        public ?int $pickupPointId = null,
        /** GC-14: what the form showed as paid with the certificate (kopecks); null = not compared. */
        public ?int $shownCertificate = null,
        /** LP-15: the points the form showed as spent; null = not compared. */
        public ?int $shownPoints = null,
        /** CO-05: the company the form showed («Покупаю как»; 0 = as myself); null = no choice was shown. */
        public ?int $shownCompany = null,
        /** DZ-08: the delivery term the page showed («» — none); null when the caller shows none. */
        public ?string $shownDeliveryTerm = null,
    ) {}
}
