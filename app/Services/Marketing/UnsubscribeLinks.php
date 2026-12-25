<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Models\Customer;
use Illuminate\Support\Facades\URL;

/**
 * SB-07: the signed refusal address of advertising mail. No expiry, no sign-in; `m` names the message it came from.
 */
final class UnsubscribeLinks
{
    public static function email(Customer $customer, ?int $messageId = null): string
    {
        return URL::signedRoute('marketing.unsubscribe', array_filter(['uuid' => $customer->uuid, 'm' => $messageId]));
    }
}
