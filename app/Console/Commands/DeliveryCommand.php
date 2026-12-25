<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\SyncPickupPoints;
use App\Services\Delivery\Carriers\CarrierManager;
use App\Services\Delivery\DeliveryFeatures;
use App\Services\Delivery\PickupSync;
use Illuminate\Console\Command;

/**
 * NF-128: the one command of stage 32. It only queues jobs. Without the option (every 10 minutes) it continues an
 * interrupted synchronisation; with `--sync-points` (nightly) it starts one per service. While the features are off it
 * reads nothing but the settings. Shipments and tracking add their steps here.
 */
class DeliveryCommand extends Command
{
    protected $signature = 'shop:delivery {--sync-points : Load the pickup points of every enabled delivery service}';

    protected $description = 'Delivery services: pickup points and interrupted work (TZ section 42)';

    public function handle(DeliveryFeatures $features, CarrierManager $carriers, PickupSync $sync): int
    {
        if (! $features->pickup()) {
            return self::SUCCESS;
        }

        if ($this->option('sync-points')) {
            foreach ($carriers->enabledCodes() as $carrier) {
                if ($sync->loads($carrier)) {
                    SyncPickupPoints::dispatch($sync->start($carrier)->id);
                }
            }

            return self::SUCCESS;
        }

        foreach ($sync->stalled() as $run) {
            $run->touch();
            SyncPickupPoints::dispatch($run->id);
        }

        return self::SUCCESS;
    }
}
