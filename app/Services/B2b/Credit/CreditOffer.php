<?php

declare(strict_types=1);

namespace App\Services\B2b\Credit;

use App\Services\Sales\PaymentOption;

/**
 * CR-04: what the checkout shows: the method, or the reason why it is not offered, or nothing at all.
 */
final readonly class CreditOffer
{
    public function __construct(public ?PaymentOption $option = null, public ?string $reason = null) {}
}
