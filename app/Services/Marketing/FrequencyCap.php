<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Enums\MarketingMessageKind;
use App\Enums\MarketingMessageStatus;
use App\Models\MarketingMessage;
use App\Settings\ReengagementSettings;
use Illuminate\Database\Eloquent\Builder;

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

        $features = app(MarketingFeatures::class);

        return MarketingMessage::query()
            ->whereIn('customer_id', $customerIds)
            ->where(fn (Builder $query) => $query
                ->where('sent_at', '>', now()->subDays($days))
                ->orWhere(fn (Builder $query) => $query
                    ->whereIn('status', [MarketingMessageStatus::Queued->value, MarketingMessageStatus::Sending->value])
                    // A waiting row of a switched-off kind counts only while it is still worth sending (ML-04).
                    ->where(function (Builder $query) use ($features): void {
                        $query->whereIn('kind', array_map(fn (MarketingMessageKind $kind): string => $kind->value, $features->enabledKinds()));

                        foreach (MarketingMessageKind::cases() as $kind) {
                            if ($kind->ttlHours() !== null && ! $features->isEnabled($kind)) {
                                $query->orWhere(fn (Builder $query) => $query->where('kind', $kind->value)
                                    ->where('created_at', '>', now()->subHours($kind->ttlHours())));
                            }
                        }
                    })))
            ->distinct()
            ->pluck('customer_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }
}
