<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Enums\MarketingChannel;
use App\Enums\MarketingSkipReason;
use App\Models\Customer;

/**
 * SB-11: the only place that decides whether an advertising message may go to a customer on a channel. Planners, the
 * snapshot of recipients and the sending job all ask here.
 */
final class MarketingEligibility
{
    public function __construct(private readonly MarketingFeatures $features) {}

    public function check(Customer $customer, MarketingChannel $channel): ?MarketingSkipReason
    {
        if (! $this->features->consent()) {
            return MarketingSkipReason::ConsentDisabled;
        }

        if ($customer->anonymized_at !== null) {
            return MarketingSkipReason::Anonymized;
        }

        if ($customer->is_blocked) {
            return MarketingSkipReason::Blocked;
        }

        if ($customer->deletion_requested_at !== null) {
            return MarketingSkipReason::DeletionRequested;
        }

        if ($customer->{ConsentService::column($channel)} === null) {
            return MarketingSkipReason::NoConsent;
        }

        if (! $customer->hasVerifiedEmail()) {
            return MarketingSkipReason::EmailUnverified;
        }

        if ($channel === MarketingChannel::Email) {
            return $customer->marketing_email_failed_at !== null ? MarketingSkipReason::EmailUndeliverable : null;
        }

        $account = $customer->telegramAccount;

        return match (true) {
            $account === null => MarketingSkipReason::NoTelegram,
            $account->chat_started_at === null => MarketingSkipReason::ChatNotStarted,
            $account->bot_blocked_at !== null => MarketingSkipReason::BotBlocked,
            ! $account->notify_enabled => MarketingSkipReason::TelegramStopped,
            default => null,
        };
    }
}
