<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\RecalculateCustomerStats;
use App\Services\Marketing\MarketingFeatures;
use App\Services\Segments\SegmentBuilder;
use Illuminate\Console\Command;

/**
 * SG-06, NF-117: the nightly run. It only queues work; the builds follow the figures.
 */
class SegmentsCommand extends Command
{
    protected $signature = 'shop:segments';

    protected $description = 'Refresh the customer figures and rebuild the segments (TZ 41.2)';

    public function handle(MarketingFeatures $features, SegmentBuilder $builder): int
    {
        if (! $features->statsNeeded()) {
            $this->line(__('segments.command.off'));

            return self::SUCCESS;
        }

        $builder->markStale();
        RecalculateCustomerStats::dispatch();
        $this->line(__('segments.command.queued'));

        return self::SUCCESS;
    }
}
