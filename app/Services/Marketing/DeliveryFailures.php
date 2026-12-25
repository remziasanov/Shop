<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Enums\MarketingChannel;
use App\Enums\MarketingConsentAction;
use App\Enums\MarketingConsentSource;
use App\Models\Customer;
use App\Models\MarketingConsent;
use Illuminate\Support\Facades\DB;

/**
 * SB-12: an address the mail server refuses. The second refusal in a row stops advertising mail to it; consent is not
 * withdrawn.
 */
final class DeliveryFailures
{
    public const LIMIT = 2;

    public function rejected(int $customerId): void
    {
        DB::transaction(function () use ($customerId): void {
            $customer = Customer::query()->whereKey($customerId)->lockForUpdate()->first();

            if ($customer === null || $customer->anonymized_at !== null) {
                return;
            }

            $failures = $customer->marketing_email_failures + 1;
            $customer->forceFill(['marketing_email_failures' => min($failures, 65000)]);

            if ($failures >= self::LIMIT && $customer->marketing_email_failed_at === null) {
                $customer->forceFill(['marketing_email_failed_at' => now()]);
                MarketingConsent::query()->create([
                    'customer_id' => $customer->id,
                    'email_key' => ConsentService::emailKey($customer->email),
                    'channel' => MarketingChannel::Email,
                    'action' => MarketingConsentAction::Suspended,
                    'source' => MarketingConsentSource::DeliveryFailed,
                ]);
            }

            $customer->save();
        });
    }

    public function delivered(int $customerId): void
    {
        Customer::query()->whereKey($customerId)->where('marketing_email_failures', '>', 0)->update(['marketing_email_failures' => 0]);
    }

    public function reset(Customer $customer): void
    {
        $customer->forceFill(['marketing_email_failed_at' => null, 'marketing_email_failures' => 0])->save();
    }
}
