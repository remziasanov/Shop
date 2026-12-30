<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Enums\ConsentSource;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Services\Customers\Companies\Membership;
use App\Services\Promo\PromoViewer;
use App\Services\Sales\DeliveryOption;
use App\Services\Sales\PaymentOption;

/**
 * The checked, server side facts of a manual order: who buys, at which prices, how it is delivered and paid.
 */
final readonly class ManualOrderContext
{
    public function __construct(
        public ?Customer $customer,
        public CustomerGroup $priceGroup,
        /** The group written to the order (null for a new buyer at guest prices, like a guest checkout). */
        public ?CustomerGroup $snapshotGroup,
        public string $phone,
        public ?string $email,
        public ?DeliveryOption $delivery,
        public ?PaymentOption $payment,
        public ?string $source,
        public ?ConsentSource $consentSource,
        public bool $phoneVerified,
        /** CO-05: the company the staff member places the order for. */
        public ?Membership $company = null,
    ) {}

    /**
     * DO-05: who uses the promo code — built from the form, never from the session of the staff member.
     */
    public function promoViewer(): PromoViewer
    {
        return new PromoViewer(
            $this->priceGroup->exists ? $this->priceGroup->id : null,
            $this->customer?->id,
            $this->customer?->hasVerifiedEmail() ?? false,
            $this->email,
            $this->phone,
        );
    }
}
