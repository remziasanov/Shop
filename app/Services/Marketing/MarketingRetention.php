<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Models\Customer;
use App\Models\MarketingConsent;
use App\Models\MarketingMessage;
use App\Settings\ReengagementSettings;
use Illuminate\Database\Eloquent\Builder;

/**
 * The nightly pruning of `shop:cleanup` (ML-11, NF-122): by primary key in chunks of 1000.
 */
final class MarketingRetention
{
    public const CHUNK = 1000;

    public function messages(float $deadline): int
    {
        $months = app(ReengagementSettings::class)->log_retention_months;

        if ($months <= 0) {
            return 0;
        }

        return $this->prune(fn () => MarketingMessage::query()->where('created_at', '<', now()->subMonths($months)), $deadline);
    }

    /** Journal rows of customers anonymized longer ago than the term. */
    public function consents(float $deadline): int
    {
        $months = max(0, app(ReengagementSettings::class)->consent_log_keep_months);

        return $this->prune(fn () => MarketingConsent::query()->whereIn('customer_id', Customer::query()
            ->whereNotNull('anonymized_at')->where('anonymized_at', '<', now()->subMonths($months))->select('id')), $deadline);
    }

    /**
     * @param  callable(): (Builder<MarketingMessage>|Builder<MarketingConsent>)  $query
     */
    private function prune(callable $query, float $deadline): int
    {
        $deleted = 0;

        while (microtime(true) < $deadline) {
            $ids = $query()->orderBy('id')->limit(self::CHUNK)->pluck('id')->all();

            if ($ids === []) {
                break;
            }

            $builder = $query()->getModel()->newQuery();
            $deleted += $builder->whereKey($ids)->delete();

            if (count($ids) < self::CHUNK) {
                break;
            }
        }

        return $deleted;
    }
}
