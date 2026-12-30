<?php

declare(strict_types=1);

namespace App\Services\Delivery\Shipments;

use App\Enums\CarrierCode;
use App\Enums\DeliveryFailureKind;
use App\Enums\DeliveryRequestOperation;
use App\Enums\DeliveryState;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\QuoteMode;
use App\Enums\ShipmentEnvironment;
use App\Enums\ShipmentProblem;
use App\Enums\ShipmentState;
use App\Exceptions\CarrierFailure;
use App\Exceptions\CarrierRefusal;
use App\Exceptions\SalesException;
use App\Jobs\PollShipments;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Shipment;
use App\Models\ShipmentEvent;
use App\Models\User;
use App\Services\Delivery\Carriers\CarrierClient;
use App\Services\Delivery\Carriers\CarrierManager;
use App\Services\Delivery\Carriers\Data\TrackingEvent;
use App\Services\Delivery\Carriers\Data\TrackingSnapshot;
use App\Services\Delivery\Carriers\JournalSubject;
use App\Services\Delivery\DeliveryFeatures;
use App\Services\Users\PermissionService;
use App\Settings\DeliverySettings;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * TK-01…TK-05, D-316: asks the services where the parcels are. Only polling; repeating an answer changes nothing
 * (events are unique by shipment, code and time).
 */
final class ShipmentTracker
{
    public const STEP_SECONDS = 25;

    public const CHUNK = 20;

    public const MAX_EVENTS = 100;

    public const MAX_FAILURES = 20;

    public const CHECK_NOW_SECONDS = 300;

    /** Days after «Выполнен» or «Отменён» the parcel is still followed. */
    public const CLOSED_DAYS = 7;

    public const SLOW_AFTER_DAYS = 14;

    public const SLOW_HOURS = 12;

    private const BACKOFF_MINUTES = [30, 60, 120, 240];

    public function __construct(
        private readonly DeliveryFeatures $features,
        private readonly CarrierManager $carriers,
        private readonly CarrierClient $client,
        private readonly DeliverySettings $settings,
        private readonly ShipmentService $shipments,
        private readonly ShipmentNotifier $notifier,
        private readonly ShipmentAutomation $automation,
        private readonly PermissionService $permissions,
    ) {}

    /** @return list<CarrierCode> */
    public function carriers(): array
    {
        return array_values(array_filter(CarrierCode::cases(), fn (CarrierCode $code): bool => $this->features->trackingOf($code)));
    }

    /** TK-04: takes the due shipments and queues one job per service. */
    public function queueDue(): int
    {
        $codes = $this->carriers();

        if ($codes === []) {
            return 0;
        }

        $due = Shipment::query()->where('state', ShipmentState::Registered->value)->where('next_check_at', '<=', now())
            ->whereNull('tracking_stopped_at')->whereIn('carrier', array_map(fn (CarrierCode $c): string => $c->value, $codes))
            ->orderBy('next_check_at')->orderBy('id')->limit(min(200, max(10, $this->settings->track_batch)))->get(['id', 'carrier']);

        foreach ($due->groupBy(fn (Shipment $s): string => $s->carrier->value) as $carrier => $group) {
            $ids = array_values(array_map(intval(...), $group->pluck('id')->all()));
            // Claimed for this run, so that a slow queue does not get the same work twice.
            Shipment::query()->whereKey($ids)->update(['next_check_at' => now()->addMinutes(10)]);
            PollShipments::dispatch((string) $carrier, $ids);
        }

        return $due->count();
    }

    /**
     * @param  list<int>  $ids
     */
    public function poll(CarrierCode $carrier, array $ids, float $deadline): void
    {
        if (! $this->features->trackingOf($carrier)) {
            return;
        }

        $shipments = Shipment::query()->whereKey($ids)->where('carrier', $carrier->value)->where('state', ShipmentState::Registered->value)
            ->whereNull('tracking_stopped_at')->orderBy('id')->get()->all();
        $shipments = array_values(array_filter($shipments, fn (Shipment $shipment): bool => ! $this->stopIfDone($shipment)));

        foreach (array_chunk($shipments, self::CHUNK) as $chunk) {
            if (microtime(true) >= $deadline) {
                return;
            }

            if (! $this->ask($carrier, $chunk)) {
                return;
            }
        }
    }

    /**
     * «Проверить сейчас» (TK-05): once in five minutes per shipment; lifts a stop by time or failures.
     *
     * @throws SalesException
     * @throws AuthorizationException
     */
    public function checkNow(Shipment $shipment, User $actor): void
    {
        if (! $this->permissions->allows($actor, 'shipments.view')) {
            throw new AuthorizationException;
        }

        if (! $this->features->trackingOf($shipment->carrier) || $shipment->state !== ShipmentState::Registered || $shipment->tracking_number === null
            || $this->shipments->erased($shipment)) {
            throw new SalesException(__('shipments.errors.state'));
        }

        if (! Cache::add('delivery:check-now:'.$shipment->id, 1, self::CHECK_NOW_SECONDS)) {
            throw new SalesException(__('shipments.errors.check_too_often'));
        }

        $shipment->forceFill(['tracking_stopped_at' => null, 'check_failures' => 0]);

        if (in_array($shipment->problem, [ShipmentProblem::Stale, ShipmentProblem::Unreachable], true)) {
            $shipment->forceFill(['problem' => null, 'problem_at' => null]);
        }

        $shipment->save();

        if (! $this->ask($shipment->carrier, [$shipment])) {
            throw new SalesException(__('shipments.errors.no_answer'));
        }
    }

    /**
     * TK-01 `track_manual`: a row for a number typed in by hand, and the end of rows whose number was replaced.
     */
    public function adoptManual(int $limit = 100): int
    {
        if (! $this->settings->track_manual) {
            return 0;
        }

        $codes = array_map(fn (CarrierCode $c): string => $c->value, $this->carriers());

        if ($codes === []) {
            return 0;
        }

        Shipment::query()->where('is_manual', true)->where('state', ShipmentState::Registered->value)
            ->whereDoesntHave('order', fn (Builder $order) => $order->whereColumn('orders.tracking_number', 'shipments.tracking_number'))
            ->update(['state' => ShipmentState::Cancelled->value, 'cancelled_at' => now(), 'tracking_stopped_at' => now(), 'next_check_at' => null]);

        $orders = Order::query()->where('type', OrderType::Order->value)->whereNotNull('tracking_number')->whereIn('shipping_carrier', $codes)
            ->whereIn('status', [OrderStatus::Confirmed->value, OrderStatus::Ready->value, OrderStatus::Shipped->value])
            ->where('customer_phone', '!=', '')
            ->where('updated_at', '>', now()->subDays($this->maxDays()))
            ->whereNotIn('id', Shipment::query()->select('order_id')->whereIn('state', ShipmentState::activeValues()))
            // The window on `updated_at` is served by the index of stage 30; the oldest touched orders go first.
            ->orderBy('updated_at')->limit($limit)->get(['id', 'shipping_carrier', 'tracking_number']);

        foreach ($orders as $order) {
            DB::transaction(function () use ($order): void {
                Order::query()->whereKey($order->id)->lockForUpdate()->first();

                if (Shipment::query()->where('order_id', $order->id)->whereIn('state', ShipmentState::activeValues())->exists()) {
                    return;
                }

                (new Shipment([
                    'uuid' => (string) Str::uuid(), 'order_id' => $order->id, 'carrier' => $order->shipping_carrier,
                    'environment' => ShipmentEnvironment::Production, 'is_manual' => true, 'tracking_number' => mb_substr((string) $order->tracking_number, 0, 64),
                ]))->forceFill(['state' => ShipmentState::Registered, 'registered_at' => now(), 'next_check_at' => now()])->save();
            });
        }

        return $orders->count();
    }

    /**
     * @param  list<Shipment>  $shipments
     * @return bool false when the service is not to be asked further now
     */
    private function ask(CarrierCode $carrier, array $shipments): bool
    {
        $refs = array_map($this->shipments->ref(...), $shipments);

        try {
            /** @var list<TrackingSnapshot> $snapshots */
            $snapshots = $this->client->send($carrier, $this->carriers->driver($carrier)->trackCall($refs), DeliveryRequestOperation::Track, QuoteMode::Staff, count($shipments) === 1 ? new JournalSubject($shipments[0]->order_id, $shipments[0]->id) : null);
        } catch (CarrierFailure $e) {
            // Over the limit nothing was asked: the claim runs out by itself.
            if ($e->sent || $e->kind !== DeliveryFailureKind::Limit) {
                array_map($this->failed(...), $shipments);
            }

            return false;
        } catch (CarrierRefusal) {
            array_map($this->failed(...), $shipments);

            return false;
        }

        $found = [];

        foreach ($snapshots as $snapshot) {
            $found[$snapshot->shipment->uuid] = $snapshot;
        }

        foreach ($shipments as $shipment) {
            $this->apply($shipment->id, $found[$shipment->uuid] ?? null);
        }

        return true;
    }

    private function failed(Shipment $shipment): void
    {
        $failures = (int) $shipment->getAttribute('check_failures') + 1;
        $shipment->forceFill([
            'check_failures' => $failures,
            'last_checked_at' => now(),
            'next_check_at' => now()->addMinutes(self::BACKOFF_MINUTES[min($failures, count(self::BACKOFF_MINUTES)) - 1]),
        ] + ($failures >= self::MAX_FAILURES ? ['tracking_stopped_at' => now()] : []))->save();

        if ($failures >= self::MAX_FAILURES) {
            $this->notifier->problem($shipment, ShipmentProblem::Unreachable);
        }
    }

    private function apply(int $shipmentId, ?TrackingSnapshot $snapshot): void
    {
        $shipment = DB::transaction(function () use ($shipmentId, $snapshot): ?Shipment {
            // Lock order: order, then shipment. An anonymization that ran while the service answered wins (NF-133).
            $orderId = Shipment::query()->whereKey($shipmentId)->value('order_id');
            $order = Order::withTrashed()->whereKey($orderId)->lockForUpdate()->first();
            $shipment = Shipment::query()->whereKey($shipmentId)->lockForUpdate()->first();

            if ($order === null || $order->isErased() || $shipment === null || $shipment->state !== ShipmentState::Registered) {
                return null;
            }

            $events = $snapshot === null ? [] : $snapshot->events;
            usort($events, fn (TrackingEvent $a, TrackingEvent $b): int => [$a->happenedAt, $a->state->step() ?? 5] <=> [$b->happenedAt, $b->state->step() ?? 5]);
            $count = $shipment->events()->count();

            foreach ($events as $event) {
                if ($event->state === DeliveryState::Unknown) {
                    Log::info('Unknown status code of a delivery service', ['carrier' => $shipment->carrier->value, 'code' => mb_substr($event->code, 0, 64)]);
                }

                $at = CarbonImmutable::instance($event->happenedAt)->setTimezone((string) config('app.timezone'));
                // At the limit no more events are kept; the state still follows the newest one.
                if ($count < self::MAX_EVENTS) {
                    $count += ShipmentEvent::query()->insertOrIgnore([
                        'shipment_id' => $shipment->id,
                        'delivery_state' => $event->state->value,
                        'code' => $this->text($event->code, 64) ?? '-',
                        'text' => $this->text($event->text, 200),
                        'place' => $this->text($event->place, 100),
                        'happened_at' => $at->format('Y-m-d H:i:s'),
                        'created_at' => now()->format('Y-m-d H:i:s'),
                    ]);
                }

                $shipment->forceFill(['carrier_status_code' => $this->text($event->code, 64), 'carrier_status_text' => $this->text($event->text, 200)]);
                $since = $shipment->getAttribute('delivery_state_at');

                // An older event never moves the state back.
                if ($event->state !== DeliveryState::Unknown && ($since === null || $at->gte($since))) {
                    $shipment->forceFill(['delivery_state' => $event->state, 'delivery_state_at' => $at]);
                }
            }

            if ($shipment->delivery_state === null && $events !== []) {
                $shipment->forceFill(['delivery_state' => DeliveryState::Unknown]);
            }

            if ($snapshot?->storageUntil !== null) {
                $shipment->forceFill(['storage_until' => $snapshot->storageUntil->format('Y-m-d')]);
            }

            $registered = $shipment->getAttribute('registered_at');
            $slow = $registered !== null && $registered->lt(now()->subDays(self::SLOW_AFTER_DAYS));
            $done = in_array($shipment->delivery_state, [DeliveryState::Delivered, DeliveryState::Returned, DeliveryState::Lost], true);

            $shipment->forceFill([
                'check_failures' => 0,
                'last_checked_at' => now(),
                'next_check_at' => now()->addHours($slow ? self::SLOW_HOURS : min(24, max(1, $this->settings->track_interval_hours))),
                'tracking_stopped_at' => $done ? now() : null,
            ])->save();

            return $shipment;
        });

        if ($shipment === null) {
            return;
        }

        $this->notifier->judge($shipment);
        $this->notifier->notify($shipment);
        $this->automation->apply($shipment);
    }

    /** TK-05 */
    private function stopIfDone(Shipment $shipment): bool
    {
        $order = Order::withTrashed()->find($shipment->order_id);
        $closed = null;

        if ($order !== null && $order->status === OrderStatus::Completed) {
            $closed = $order->completed_at;
        } elseif ($order !== null && $order->status === OrderStatus::Cancelled) {
            $closed = OrderStatusHistory::query()->where('order_id', $order->id)->where('to_status', OrderStatus::Cancelled->value)->latest('id')->first()?->created_at;
        }

        $registered = $shipment->getAttribute('registered_at');
        $gone = $order === null || $order->trashed() || $order->isErased() || ($closed !== null && $closed->lt(now()->subDays(self::CLOSED_DAYS)));
        $stale = $registered !== null && $registered->lt(now()->subDays($this->maxDays()));

        if (! $gone && ! $stale) {
            return false;
        }

        $shipment->forceFill(['tracking_stopped_at' => now(), 'next_check_at' => null])->save();

        if (! $gone) {
            $this->notifier->problem($shipment, ShipmentProblem::Stale);
        }

        return true;
    }

    private function maxDays(): int
    {
        return min(120, max(14, $this->settings->track_max_days));
    }

    /** Texts of a service are untrusted (NF-131). */
    private function text(?string $value, int $length): ?string
    {
        $value = trim((string) preg_replace('/[\p{C}\s]+/u', ' ', strip_tags((string) $value)));

        return $value === '' ? null : mb_substr($value, 0, $length);
    }
}
