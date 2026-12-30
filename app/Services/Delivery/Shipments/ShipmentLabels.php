<?php

declare(strict_types=1);

namespace App\Services\Delivery\Shipments;

use App\Enums\DeliveryRequestOperation;
use App\Enums\QuoteMode;
use App\Enums\ShipmentState;
use App\Exceptions\CarrierFailure;
use App\Exceptions\CarrierRefusal;
use App\Jobs\FetchShipmentLabel;
use App\Models\Order;
use App\Models\Shipment;
use App\Services\Delivery\Carriers\CarrierClient;
use App\Services\Delivery\Carriers\CarrierManager;
use App\Services\Delivery\Carriers\Data\LabelFile;
use App\Services\Delivery\Carriers\Data\ShipmentRef;
use App\Services\Delivery\Carriers\JournalSubject;
use App\Services\Delivery\DeliveryFeatures;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * SH-08, NF-133: the label of a shipment, on the private disk only: a PDF (by its signature) of at most 5 MB, kept 30
 * days.
 */
final class ShipmentLabels
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    public const MAX_ATTEMPTS = 5;

    public const KEEP_DAYS = 30;

    public function __construct(
        private readonly CarrierManager $carriers,
        private readonly CarrierClient $client,
        private readonly DeliveryFeatures $features,
    ) {}

    public function supported(Shipment $shipment): bool
    {
        return $shipment->state === ShipmentState::Registered && ! $shipment->is_manual && $this->features->shipmentsWith($shipment->carrier)
            && $this->carriers->driver($shipment->carrier)->capabilities()->label
            && ! Order::withTrashed()->findOrFail($shipment->order_id)->isErased();
    }

    /** «Получить этикетку»: queued, with a fresh count of attempts. */
    public function request(Shipment $shipment): void
    {
        if ($this->supported($shipment)) {
            Shipment::query()->whereKey($shipment->id)->update(['label_attempts' => 0, 'error_text' => null]);
            FetchShipmentLabel::dispatch($shipment->id);
        }
    }

    public function fetch(int $shipmentId): void
    {
        $shipment = Shipment::query()->find($shipmentId);

        if ($shipment === null || ! $this->supported($shipment) || $shipment->getAttribute('label_path') !== null) {
            return;
        }

        $attempt = (int) $shipment->getAttribute('label_attempts') + 1;
        Shipment::query()->whereKey($shipment->id)->update(['label_attempts' => $attempt]);

        try {
            $file = $this->client->send($shipment->carrier, $this->carriers->driver($shipment->carrier)->labelCall(new ShipmentRef($shipment->uuid, $shipment->carrier_ref, $shipment->tracking_number)), DeliveryRequestOperation::Label, QuoteMode::Staff, new JournalSubject($shipment->order_id, $shipment->id));
        } catch (CarrierFailure|CarrierRefusal) {
            $file = null;
        }

        if ($file instanceof LabelFile && strlen($file->content) <= self::MAX_BYTES && str_starts_with($file->content, '%PDF-')) {
            $this->store($shipment, $file->content);
        } elseif ($attempt < self::MAX_ATTEMPTS) {
            FetchShipmentLabel::dispatch($shipment->id)->delay(now()->addMinute());
        } else {
            Shipment::query()->whereKey($shipment->id)->update(['error_text' => __('shipments.errors.label')]);
        }
    }

    /** Under the lock of the order: an anonymization that ran while the service answered wins (NF-133). */
    private function store(Shipment $shipment, string $content): void
    {
        DB::transaction(function () use ($shipment, $content): void {
            $order = Order::withTrashed()->whereKey($shipment->order_id)->lockForUpdate()->first();

            if ($order === null || $order->isErased()) {
                return;
            }

            $path = 'shipments/'.$shipment->uuid.'.pdf';
            Storage::disk('local')->put($path, $content);
            Shipment::query()->whereKey($shipment->id)->update(['label_path' => $path, 'error_text' => null]);
        });
    }

    public function delete(Shipment $shipment): void
    {
        $path = $shipment->getAttribute('label_path');

        if ($path !== null) {
            Shipment::query()->whereKey($shipment->id)->update(['label_path' => null]);
            $shipment->setAttribute('label_path', null)->syncOriginalAttribute('label_path');
            // After the commit of the caller's transaction (at once without one): a rollback keeps the file.
            DB::afterCommit(fn () => Storage::disk('local')->delete($path));
        }
    }

    /** Removes old labels (`shop:cleanup`); in portions. */
    public function purge(float $deadline): int
    {
        $removed = 0;

        Shipment::query()->whereNotNull('label_path')->where('registered_at', '<', now()->subDays(self::KEEP_DAYS))
            ->chunkById(200, function ($shipments) use (&$removed, $deadline): bool {
                foreach ($shipments as $shipment) {
                    $this->delete($shipment);
                    $removed++;
                }

                return microtime(true) < $deadline;
            });

        return $removed;
    }
}
