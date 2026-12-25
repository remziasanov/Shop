<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Enums\MarketingChannel;
use App\Enums\MarketingSkipReason;
use App\Models\Customer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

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

    /**
     * The same conditions as {@see check()} in SQL, for the snapshot of recipients (ML-16).
     *
     * @param  Builder<Customer>  $query
     * @return Builder<Customer>
     */
    public function constrain(Builder $query, MarketingChannel $channel): Builder
    {
        if (! $this->features->consent()) {
            return $query->whereRaw('1 = 0');
        }

        $query->whereNull('customers.anonymized_at')
            ->where('customers.is_blocked', false)
            ->whereNull('customers.deletion_requested_at')
            ->whereNotNull('customers.'.ConsentService::column($channel))
            ->whereNotNull('customers.email_verified_at');

        if ($channel === MarketingChannel::Email) {
            return $query->whereNull('customers.marketing_email_failed_at');
        }

        return $query->whereExists(fn (QueryBuilder $accounts) => $accounts->selectRaw('1')->from('telegram_accounts')
            ->whereColumn('telegram_accounts.customer_id', 'customers.id')
            ->whereNotNull('telegram_accounts.chat_started_at')
            ->whereNull('telegram_accounts.bot_blocked_at')
            ->where('telegram_accounts.notify_enabled', true));
    }
}
