<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Enums\MarketingMessageStatus;
use App\Models\MarketingMessage;
use App\Settings\ReengagementSettings;

/**
 * ML-05: planners of cart reminders and chains write nothing to a customer who got, or is about to get, any
 * advertising message within `customer_interval_days`. When several kinds are due together, plan them in the order of
 * MarketingMessageKind::planOrder(); each pass then sees the rows of the previous one.
 */
final class FrequencyCap
{
    /**
     * @param  list<int>  $customerIds
     * @return list<int> the ids among them that must not get another message now
     */
    public function blocked(array $customerIds): array
    {
        $days = app(ReengagementSettings::class)->customer_interval_days;

        if ($days <= 0 || $customerIds === []) {
            return [];
        }

        return MarketingMessage::query()
            ->whereIn('customer_id', $customerIds)
            ->where(fn ($query) => $query
                ->where('sent_at', '>', now()->subDays($days))
                ->orWhereIn('status', [MarketingMessageStatus::Queued->value, MarketingMessageStatus::Sending->value]))
            ->distinct()
            ->pluck('customer_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }
}
