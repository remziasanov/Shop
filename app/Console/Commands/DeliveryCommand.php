<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\RunShipmentFollowUps;
use App\Jobs\SyncPickupPoints;
use App\Services\Delivery\Carriers\CarrierManager;
use App\Services\Delivery\DeliveryAudit;
use App\Services\Delivery\DeliveryFeatures;
use App\Services\Delivery\PickupSync;
use App\Services\Delivery\Shipments\ShipmentTracker;
use Illuminate\Console\Command;

/**
 * NF-128: the one command of stage 32. It only queues jobs. Without an option (every 10 minutes) it continues an
 * interrupted synchronisation, polls the due shipments and queues their follow-ups; with `--sync-points` (nightly) it
 * starts a synchronisation per service; `--audit` (by hand) only reports. While the features are off it reads nothing
 * but the settings.
 */
class DeliveryCommand extends Command
{
    protected $signature = 'shop:delivery {--sync-points : Load the pickup points of every enabled delivery service} {--audit : Report inconsistencies of orders and shipments}';

    protected $description = 'Delivery services: pickup points, shipments and tracking (TZ section 42)';

    public function handle(DeliveryFeatures $features, CarrierManager $carriers, PickupSync $sync): int
    {
        if ($this->option('audit')) {
            foreach (app(DeliveryAudit::class)->run() as $line) {
                $this->line($line);
            }

            return self::SUCCESS;
        }

        if ($this->option('sync-points')) {
            if (! $features->pickup()) {
                return self::SUCCESS;
            }

            foreach ($carriers->enabledCodes() as $carrier) {
                if ($sync->loads($carrier)) {
                    SyncPickupPoints::dispatch($sync->start($carrier)->id);
                }
            }

            return self::SUCCESS;
        }

        if ($features->tracking()) {
            app(ShipmentTracker::class)->queueDue();
        }

        if ($features->shipments() || $features->tracking()) {
            RunShipmentFollowUps::dispatch();
        }

        if ($features->pickup()) {
            foreach ($sync->stalled() as $run) {
                $run->touch();
                SyncPickupPoints::dispatch($run->id);
            }
        }

        return self::SUCCESS;
    }
}
