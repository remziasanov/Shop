<?php

declare(strict_types=1);

namespace App\Enums;

/** DZ-05, DZ-06: why a delivery method cannot be chosen for an order. */
enum DeliveryUnavailable: string
{
    case NotServed = 'not_served';
    case TooHeavy = 'too_heavy';
    case Disabled = 'disabled';
    case NeedsPostal = 'needs_postal';

    public function message(): string
    {
        return __('delivery.errors.'.$this->value);
    }

    /** A method that does not serve the address is not listed; a too heavy order or a missing index is shown with the reason. */
    public function hidesMethod(): bool
    {
        return $this !== self::TooHeavy && $this !== self::NeedsPostal;
    }
}
