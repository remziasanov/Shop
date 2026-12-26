<?php

declare(strict_types=1);

namespace App\Services\Loyalty;

use App\Models\Customer;

/** LP-26: the customer switches the notices about points off and on. */
final class LoyaltyNoticeSettings
{
    public function set(Customer $customer, bool $wanted): void
    {
        $customer->forceFill(['loyalty_notices' => $wanted])->save();
    }
}
