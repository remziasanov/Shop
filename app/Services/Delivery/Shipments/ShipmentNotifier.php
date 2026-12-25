<?php

declare(strict_types=1);

namespace App\Services\Delivery\Shipments;

use App\Enums\DeliveryState;
use App\Enums\ShipmentEnvironment;
use App\Enums\ShipmentProblem;
use App\Enums\ShipmentState;
use App\Jobs\SendShipmentMail;
use App\Jobs\SendTelegramNotification;
use App\Models\Order;
use App\Models\Shipment;
use App\Services\Customers\CustomerNotificationService;
use App\Services\Delivery\DeliveryFeatures;
use App\Services\Notifications\HtmlEscaper;
use App\Services\Notifications\TelegramNotifier;
use App\Services\Telegram\CustomerTelegramNotifier;
use App\Settings\DeliverySettings;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * TK-10: «ждёт в пункте выдачи» and «передан курьеру» to the buyer, once per shipment, within 24 hours and not at night;
 * the problems of a shipment to the staff, once per problem.
 */
final class ShipmentNotifier
{
    public const FRESH_HOURS = 24;

    public const NIGHT_FROM = 22;

    public const NIGHT_TO = 8;

    /** Days before the end of storage at which the staff is warned (less than two). */
    public const STORAGE_DAYS = 2;

    public function __construct(
        private readonly DeliveryFeatures $features,
        private readonly DeliverySettings $settings,
        private readonly CustomerNotificationService $cabinet,
    ) {}

    public function notify(Shipment $shipment): void
    {
        $column = match ($shipment->delivery_state) {
            DeliveryState::Arrived => $this->settings->notify_shipment_arrived ? 'arrived_notified_at' : null,
            DeliveryState::Courier => $this->settings->notify_shipment_courier ? 'courier_notified_at' : null,
            default => null,
        };
        $at = $shipment->getAttribute('delivery_state_at');
        $hour = (int) CarbonImmutable::now((string) config('app.timezone'))->format('G');

        if ($column === null || ! $this->features->tracking() || $shipment->state !== ShipmentState::Registered
            || $shipment->environment !== ShipmentEnvironment::Production || $at === null || $at->lt(now()->subHours(self::FRESH_HOURS))
            || $hour >= self::NIGHT_FROM || $hour < self::NIGHT_TO) {
            return;
        }

        $order = Order::query()->find($shipment->order_id);

        if ($order === null || $order->customer_phone === '') {
            return;
        }

        // The mark is taken first: one notice per shipment whatever runs in parallel.
        if (Shipment::query()->whereKey($shipment->id)->whereNull($column)->update([$column => now()]) !== 1) {
            return;
        }

        $arrived = $shipment->delivery_state === DeliveryState::Arrived;

        foreach ([
            function () use ($order, $arrived): void {
                if (filled($order->customer_email)) {
                    SendShipmentMail::dispatch($order->id, $arrived);
                }
            },
            fn () => $this->cabinet->notifyShipment($order, $shipment, $arrived),
            fn () => app(CustomerTelegramNotifier::class)->shipmentMoved($order, $shipment, $arrived),
        ] as $channel) {
            try {
                $channel();
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /** Notices held back by the night or by a crash. */
    public function pending(float $deadline): void
    {
        if (! $this->features->tracking()) {
            return;
        }

        Shipment::query()->where('state', ShipmentState::Registered->value)
            ->where('delivery_state_at', '>=', now()->subHours(self::FRESH_HOURS))
            ->where(fn ($query) => $query->where(fn ($q) => $q->where('delivery_state', DeliveryState::Arrived->value)->whereNull('arrived_notified_at'))
                ->orWhere(fn ($q) => $q->where('delivery_state', DeliveryState::Courier->value)->whereNull('courier_notified_at')))
            ->chunkById(100, function ($shipments) use ($deadline): bool {
                foreach ($shipments as $shipment) {
                    $this->notify($shipment);
                }

                return microtime(true) < $deadline;
            });

        Shipment::query()->where('state', ShipmentState::Registered->value)->where('delivery_state', DeliveryState::Arrived->value)
            ->whereNull('tracking_stopped_at')->whereNotNull('storage_until')
            ->where('storage_until', '<', now()->addDays(self::STORAGE_DAYS)->toDateString())
            ->where(fn ($query) => $query->whereNull('problem')->orWhere('problem', '!=', ShipmentProblem::StorageEnding->value))
            ->limit(100)->get()->each(fn (Shipment $shipment) => $this->judge($shipment));
    }

    /** The problem the state of the parcel stands for (TK-10). */
    public function judge(Shipment $shipment): void
    {
        $until = $shipment->getAttribute('storage_until');
        $problem = match ($shipment->delivery_state) {
            DeliveryState::NotDelivered => ShipmentProblem::NotDelivered,
            DeliveryState::Returning => ShipmentProblem::Returning,
            DeliveryState::Returned => ShipmentProblem::Returned,
            DeliveryState::Lost => ShipmentProblem::Lost,
            DeliveryState::Arrived => $until !== null && $until->lt(now()->startOfDay()->addDays(self::STORAGE_DAYS)) ? ShipmentProblem::StorageEnding : null,
            default => null,
        };

        if ($problem !== null) {
            $this->problem($shipment, $problem);
        }
    }

    /** «Разобрано»: the mark stays, so the same problem is not raised again. */
    public function resolve(Shipment $shipment): void
    {
        Shipment::query()->whereKey($shipment->id)->whereNotNull('problem')->update(['problem_resolved_at' => now()]);
    }

    /** Marks a problem once: the same one again, resolved or not, changes nothing. */
    public function problem(Shipment $shipment, ShipmentProblem $problem): void
    {
        if ($shipment->problem === $problem) {
            return;
        }

        $shipment->forceFill(['problem' => $problem, 'problem_at' => now(), 'problem_resolved_at' => null])->save();

        if (! $this->settings->notify_shipment_problem || ! app(TelegramNotifier::class)->isEnabled()) {
            return;
        }

        $number = Order::withTrashed()->whereKey($shipment->order_id)->value('number');

        SendTelegramNotification::dispatch($shipment->order_id, SendTelegramNotification::SHIPMENT_PROBLEM,
            HtmlEscaper::e(__('shipments.problem_message', ['number' => (string) $number, 'carrier' => $shipment->carrier->label(), 'problem' => $problem->label()])),
            $problem->value);
    }
}
