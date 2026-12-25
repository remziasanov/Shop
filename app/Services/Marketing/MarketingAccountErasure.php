<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Enums\MarketingMessageStatus;
use App\Models\Customer;
use App\Models\CustomerSegmentMember;
use App\Models\CustomerStat;
use App\Models\MarketingConsent;
use App\Models\MarketingMessage;
use App\Models\PromoCode;
use App\Settings\ReengagementSettings;

/**
 * NF-122: what anonymization removes of TZ section 41. Called inside the transaction of CustomerAnonymizer, which also
 * clears the consent columns. The journal stays for `consent_log_keep_months` as proof of consent.
 */
final class MarketingAccountErasure
{
    public function erase(Customer $customer): void
    {
        MarketingMessage::query()->where('customer_id', $customer->id)
            ->where(fn ($query) => $query
                ->where('status', MarketingMessageStatus::Queued->value)
                ->orWhere(fn ($query) => $query->where('status', MarketingMessageStatus::Sending->value)->whereNull('send_started_at')))
            ->update(['status' => MarketingMessageStatus::Cancelled->value]);

        CustomerStat::query()->where('customer_id', $customer->id)->delete();
        CustomerSegmentMember::query()->where('customer_id', $customer->id)->delete();
        PromoCode::query()->where('customer_id', $customer->id)->where('usage_count', 0)->update(['is_active' => false]);

        if (app(ReengagementSettings::class)->consent_log_keep_months <= 0) {
            MarketingConsent::query()->where('customer_id', $customer->id)->delete();
        }
    }
}
