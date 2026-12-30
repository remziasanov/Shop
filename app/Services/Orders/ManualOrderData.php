<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Enums\ConsentSource;
use App\Services\Delivery\Destination;
use Carbon\CarbonInterface;

/**
 * What the «Создать заказ» form asks for (DO-02…DO-11). Money is integer kopecks. Everything here comes from a client
 * and is re-checked by {@see ManualOrderResolver} and {@see OrderEditor}.
 *
 * `uuid` is issued when the page opens (DO-10): saving it twice creates one order. `deliveryMethod` and `paymentMethod`
 * are method codes of the sales settings; `deliveryPrice` null means «by the rules of the method». `groupId` is the price
 * group chosen for a new buyer and is ignored for a found customer.
 */
final readonly class ManualOrderData
{
    /**
     * @param  list<EditItem>  $items
     */
    public function __construct(
        public string $uuid,
        public array $items,
        public string $customerName,
        public string $customerPhone,
        public ?string $customerEmail = null,
        public ?int $customerId = null,
        public ?int $groupId = null,
        public ?string $deliveryMethod = null,
        public ?string $deliveryAddress = null,
        public ?int $deliveryPrice = null,
        public ?string $paymentMethod = null,
        public ?CarbonInterface $desiredDate = null,
        public int $manualDiscount = 0,
        public ?string $promoCode = null,
        public ?string $source = null,
        public ?string $customerComment = null,
        public ?string $managerComment = null,
        public bool $consent = false,
        public ?ConsentSource $consentSource = null,
        public bool $ageConfirmed = false,
        public bool $notifyCustomer = false,
        public bool $paymentReceived = false,
        public ?int $paymentAmount = null,
        /** DS-20: «Применить автоматические скидки»; acts only while the feature is on. */
        public bool $applyDiscounts = true,
        /** RV-27: «Покупатель согласен на напоминание об отзыве»; counts only while the reminders are on. */
        public bool $reviewRequest = false,
        /** DO-06, DL-13: region and city of a zones method. */
        public ?Destination $destination = null,
        /** DO-06, DL-13: the pickup point of a pickup method. */
        public ?int $pickupPointId = null,
        /** GC-18: the certificate whose code the staff member typed. */
        public ?int $certificateId = null,
        /** LP-17: «Списать баллы покупателя», whole points. */
        public int $points = 0,
        /** CR-08: why a sum above the credit limit is allowed (`credit.override`). */
        public ?string $creditReason = null,
        /** CO-05: «Покупает как»: a company of the found customer; null = as themselves. */
        public ?int $companyId = null,
    ) {}

    /**
     * A copy with some fields replaced.
     *
     * @param  array<string, mixed>  $changes  constructor argument name => new value
     */
    public function with(array $changes): self
    {
        return new self(...array_merge(get_object_vars($this), $changes));
    }
}
