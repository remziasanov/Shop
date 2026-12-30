<?php

declare(strict_types=1);

namespace App\Services\Delivery\Shipments;

use App\Enums\AuditAction;
use App\Enums\CarrierCode;
use App\Enums\CarrierService;
use App\Enums\DeliveryFailureKind;
use App\Enums\DeliveryRequestOperation;
use App\Enums\DeliveryRequestOutcome;
use App\Enums\DeliveryState;
use App\Enums\OrderChangeKind;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\QuoteMode;
use App\Enums\ShipmentEnvironment;
use App\Enums\ShipmentProblem;
use App\Enums\ShipmentState;
use App\Exceptions\CancellationRunning;
use App\Exceptions\CarrierFailure;
use App\Exceptions\CarrierRefusal;
use App\Exceptions\SalesException;
use App\Exceptions\ShipmentException;
use App\Jobs\RegisterShipment;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderChange;
use App\Models\OrderDelivery;
use App\Models\OrderItem;
use App\Models\PickupPoint;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Delivery\Carriers\CarrierClient;
use App\Services\Delivery\Carriers\CarrierManager;
use App\Services\Delivery\Carriers\Data\CarrierQuote;
use App\Services\Delivery\Carriers\Data\Place;
use App\Services\Delivery\Carriers\Data\QuoteRequest;
use App\Services\Delivery\Carriers\Data\ShipmentInfo;
use App\Services\Delivery\Carriers\Data\ShipmentReceipt;
use App\Services\Delivery\Carriers\Data\ShipmentRef;
use App\Services\Delivery\Carriers\Data\ShipmentRequest;
use App\Services\Delivery\Carriers\JournalSubject;
use App\Services\Delivery\CityDirectory;
use App\Services\Delivery\DeliveryFeatures;
use App\Services\Delivery\Destination;
use App\Services\Delivery\OrderDeliveryRecorder;
use App\Services\Delivery\OrderWeight;
use App\Services\Delivery\Parcel;
use App\Services\Delivery\PickupPointSearch;
use App\Services\Orders\OrderService;
use App\Services\Orders\PaymentSummary;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use App\Settings\OrderDeskSettings;
use App\Support\Money;
use App\Support\PhoneNormalizer;
use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * SH-02…SH-09, D-315: the shipments of the orders. One active shipment per order and one hand-over to the service per
 * shipment, both by conditional writes under a lock of the order row; an unknown outcome is never repeated by itself.
 * The only writer of `shipments` together with {@see ShipmentTracker} (NF-137). Lock order: order, then shipment.
 */
final class ShipmentService
{
    /** SH-05: minutes an asynchronous registration is waited for. */
    public const REGISTRATION_MINUTES = 120;

    /** A claimed hand-over without any answer this old was lost with its job. */
    public const LOST_MINUTES = 10;

    public const COMMENT_LENGTH = 200;

    public const CANCEL_CLAIM_MINUTES = 5;

    private const STATUSES = [OrderStatus::Confirmed, OrderStatus::Ready, OrderStatus::Shipped];

    public function __construct(
        private readonly DeliveryFeatures $features,
        private readonly CarrierManager $carriers,
        private readonly CarrierClient $client,
        private readonly OrderService $orders,
        private readonly OrderDeliveryRecorder $recorder,
        private readonly OrderWeight $weights,
        private readonly PickupPointSearch $points,
        private readonly CityDirectory $cities,
        private readonly PermissionService $permissions,
        private readonly ShipmentLabels $labels,
        private readonly ShipmentNotifier $notifier,
    ) {}

    /** The active shipment of the order; null when there is none. */
    public function activeFor(Order $order): ?Shipment
    {
        return Shipment::query()->where('order_id', $order->id)->whereIn('state', ShipmentState::activeValues())->latest('id')->first();
    }

    /** The shipment the order card shows; read once for the page (NF-129). */
    public function currentFor(Order $order): ?Shipment
    {
        return $order->loadMissing('cardShipment')->cardShipment;
    }

    /** SH-03: whether the button is offered for this order. */
    public function offers(Order $order): bool
    {
        return $this->features->shipments() && $order->type === OrderType::Order && in_array($order->status, self::STATUSES, true)
            && ! $order->isErased() && $this->creatingCarriers() !== [] && ! $this->blocks($this->currentFor($order));
    }

    /**
     * Whether a shipment stands in the way of a new one. A row that only follows a number typed by hand does not
     * (TK-01): creating a shipment replaces that number (SH-06).
     */
    private function blocks(?Shipment $shipment): bool
    {
        return $shipment !== null && ! $shipment->is_manual && $shipment->state->isActive();
    }

    /**
     * SH-03: the destination is typed in the form while the order has none of its own — also for the row an earlier,
     * refused shipment of a fixed method left behind.
     */
    public function typesDestination(?OrderDelivery $row): bool
    {
        return $row === null || $row->method_code === '';
    }

    /** @return array<string, string> code => name of the services a shipment may be created with */
    public function creatingCarriers(): array
    {
        $options = [];

        foreach ($this->carriers->enabledCodes() as $code) {
            if ($this->features->shipmentsWith($code)) {
                $options[$code->value] = $code->label();
            }
        }

        return $options;
    }

    public function delivery(Order $order): ?OrderDelivery
    {
        return OrderDelivery::query()->where('order_id', $order->id)->first();
    }

    public function parcel(Order $order): Parcel
    {
        return $this->weights->of($order)['parcel'];
    }

    /** SH-07: what is still to be paid, by the payment journal; nothing while payment marks say it is paid. */
    public function defaultCod(Order $order): int
    {
        return PaymentSummary::of($order)->remaining();
    }

    public function itemsTotal(Order $order): int
    {
        return Money::fromRubles($order->items_total ?? '0');
    }

    /**
     * SH-04: everything that is checked before a service is asked, by form field. Nothing is written.
     *
     * @return array<string, string>
     */
    public function errors(Order $order, ShipmentData $data): array
    {
        $errors = [];

        if ($order->type !== OrderType::Order || ! in_array($order->status, self::STATUSES, true)) {
            $errors['carrier'] = __('shipments.errors.order_status');
        } elseif (! $this->features->shipmentsWith($data->carrier)) {
            $errors['carrier'] = __('shipments.errors.carrier_off');
        } elseif ($this->blocks($this->activeFor($order))) {
            $errors['carrier'] = __('shipments.errors.exists');
        }

        if ($errors !== []) {
            return $errors;
        }

        $config = $this->carriers->config($data->carrier);

        if ($order->isErased() || ($order->customer_id !== null && Customer::query()->whereKey($order->customer_id)->whereNotNull('anonymized_at')->exists())) {
            $errors['carrier'] = __('shipments.errors.anonymized');
        } elseif (preg_match('/^\+7\d{10}$/', (string) PhoneNormalizer::normalize($order->customer_phone)) !== 1) {
            $errors['recipient'] = __('shipments.errors.phone');
        }

        $row = $this->delivery($order);
        $destination = $this->destination($row, $data);

        if ($destination === null) {
            $errors['region'] = __('delivery.errors.destination_required');
        } elseif (($this->cities->carriersOf($destination->regionCode, $destination->cityKey)[$data->carrier->value] ?? '') === '' && $destination->postalCode === null) {
            $errors['postal'] = __('delivery.errors.needs_postal');
        }

        if ($data->service === CarrierService::Post && $destination !== null && $destination->postalCode === null) {
            $errors['postal'] = __('delivery.errors.needs_postal');
        }

        $parcel = $this->parcelOf($data);

        if ($parcel === null) {
            $errors['weight'] = __('shipments.errors.measures');
        } elseif ($parcel->weightG > $config->maxWeightG || ($config->maxSideMm !== null && max($parcel->lengthMm, $parcel->widthMm, $parcel->heightMm) > $config->maxSideMm)) {
            $errors['weight'] = __('delivery.errors.too_heavy');
        }

        if ($data->service === CarrierService::Pickup) {
            $point = $destination === null ? null : $this->point($row, $data, $destination);

            if ($point === null || $this->points->unfit($point, $parcel) !== null) {
                $errors['pickup_point'] = __('delivery.errors.pickup_unavailable');
            } elseif ($data->codAmount > 0 && $point->cash === false && $point->card === false) {
                $errors['cod'] = __('shipments.errors.point_no_payment');
            }
        } elseif (trim((string) $order->delivery_address) === '') {
            $errors['recipient'] = __('shipments.errors.address');
        }

        $total = Money::fromRubles($order->total ?? '0');

        if ($data->declaredValue < 0 || $data->declaredValue > $total) {
            $errors['declared_value'] = __('shipments.errors.declared_value');
        }

        if ($data->codAmount < 0 || $data->codAmount > $total) {
            $errors['cod'] = __('shipments.errors.cod_amount');
        } elseif ($data->codAmount > 0 && ! $this->takesCod($data->carrier)) {
            $errors['cod'] = __('shipments.errors.cod_off');
        }

        if ($order->items()->doesntExist()) {
            $errors['carrier'] = __('shipments.errors.empty');
        }

        return $errors;
    }

    /**
     * «Создать отправление» (SH-05): under a lock of the order one row in `requested`, handed to the service in the
     * background.
     *
     * @throws ShipmentException
     * @throws AuthorizationException
     */
    public function request(int $orderId, ShipmentData $data, User $actor): Shipment
    {
        $this->authorize($actor, 'shipments.create');

        return DB::transaction(function () use ($orderId, $data, $actor): Shipment {
            $order = Order::query()->whereKey($orderId)->lockForUpdate()->first()
                ?? throw new SalesException(__('order_edit.errors.not_found'));
            $errors = $this->errors($order, $data);

            // SH-07: the sum is the unpaid rest (nothing where cash on delivery is off) unless the staff member may change money.
            $expected = $this->takesCod($data->carrier) ? $this->defaultCod($order) : 0;

            if ($data->codAmount !== $expected && ! $this->permissions->allows($actor, 'orders.payment')) {
                $errors['cod'] = __('shipments.errors.cod_rights');
            }

            if ($errors !== []) {
                throw new ShipmentException($errors);
            }

            $config = $this->carriers->config($data->carrier);
            $row = $this->delivery($order);
            $destination = $this->destination($row, $data) ?? throw new ShipmentException(['region' => __('delivery.errors.destination_required')]);
            $point = $data->service === CarrierService::Pickup ? $this->point($row, $data, $destination) : null;

            if ($row === null || $this->typesDestination($row)) {
                $row = $this->recorder->forShipment($order, $destination, $data->carrier, $data->service);
            }

            if ($point !== null && $point->id !== $row->pickup_point_id) {
                $this->changePoint($order, $row, $point, $actor);
            }

            $shipment = new Shipment([
                'uuid' => (string) Str::uuid(),
                'order_id' => $order->id,
                'carrier' => $data->carrier,
                'environment' => $config->environment,
                'service' => $data->service,
                'tariff_code' => $data->tariffCode === null || $data->tariffCode === '' ? null : mb_substr($data->tariffCode, 0, 40),
                'pickup_point_code' => $point?->code,
                'weight_g' => $data->weightG,
                'length_mm' => $data->lengthMm,
                'width_mm' => $data->widthMm,
                'height_mm' => $data->heightMm,
                'carrier_comment' => $data->comment === null || trim($data->comment) === '' ? null : mb_substr(trim($data->comment), 0, self::COMMENT_LENGTH),
                'notify_customer' => $data->notifyCustomer,
                'created_by' => $actor->id,
            ]);
            $shipment->forceFill([
                'state' => ShipmentState::Requested,
                'declared_value' => Money::toRubles($data->declaredValue),
                'cod_amount' => Money::toRubles($data->codAmount),
            ])->save();

            DB::afterCommit(fn () => RegisterShipment::dispatch($shipment->id));

            return $shipment;
        });
    }

    /**
     * «Рассчитать» in the form: the tariffs of the service for these data (SH-03).
     *
     * @return list<CarrierQuote> of the chosen kind of delivery
     *
     * @throws SalesException
     * @throws AuthorizationException
     */
    public function quote(Order $order, ShipmentData $data, User $actor): array
    {
        $this->authorize($actor, 'shipments.create');
        $destination = $this->destination($this->delivery($order), $data);
        $parcel = $this->parcelOf($data);

        if ($order->isErased() || ! $this->features->shipmentsWith($data->carrier) || $destination === null || $parcel === null) {
            throw new SalesException(__('shipments.errors.quote_data'));
        }

        $config = $this->carriers->config($data->carrier);
        $request = new QuoteRequest(
            new Place($config->originRegion, $config->originCity, $config->originPostal === '' ? null : $config->originPostal),
            $this->place($data->carrier->value, $destination),
            $parcel->weightG,
            $parcel->lengthMm,
            $parcel->widthMm,
            $parcel->heightMm,
            $data->declaredValue,
            $config->tariffs,
        );

        try {
            $quotes = $this->client->send($data->carrier, $this->carriers->driver($data->carrier)->quoteCall($request), DeliveryRequestOperation::Quote, QuoteMode::Staff, new JournalSubject($order->id));
        } catch (CarrierRefusal $e) {
            throw new SalesException(__('shipments.errors.refused', ['reason' => $e->getMessage()]));
        } catch (CarrierFailure) {
            throw new SalesException(__('shipments.errors.no_answer'));
        }

        return array_values(array_filter($quotes, fn (CarrierQuote $quote): bool => $quote->service === $data->service));
    }

    /** The background hand-over (SH-05): at most once per shipment. */
    public function register(int $shipmentId): void
    {
        $claimed = Shipment::query()->whereKey($shipmentId)->where('state', ShipmentState::Requested->value)->whereNull('requested_at')
            ->update(['requested_at' => now()]);

        if ($claimed !== 1) {
            return;
        }

        $shipment = Shipment::query()->findOrFail($shipmentId);

        try {
            $request = $this->buildRequest($shipment);

            if ($request === null) {
                $this->fail($shipment, __('shipments.errors.not_sent'));

                return;
            }

            $call = $this->carriers->driver($shipment->carrier)->createShipmentCall($request);
        } catch (Throwable $e) {
            report($e);
            $this->fail($shipment, __('shipments.errors.not_sent'));

            return;
        }

        try {
            /** @var ShipmentReceipt $receipt */
            $receipt = $this->client->send($shipment->carrier, $call, DeliveryRequestOperation::Create, QuoteMode::Staff, $this->subject($shipment));
        } catch (CarrierRefusal $e) {
            $this->fail($shipment, $e->getMessage(), DeliveryRequestOutcome::Refusal->value);

            return;
        } catch (CarrierFailure $e) {
            if ($e->sent) {
                $this->setState($shipment, ShipmentState::Unknown, $e->getMessage(), $e->kind->value);
            } elseif ($e->kind === DeliveryFailureKind::Limit) {
                // Nothing left the shop: `shop:delivery` tries again (DL-10).
                Shipment::query()->whereKey($shipment->id)->update(['requested_at' => null]);
            } else {
                $this->fail($shipment, __('shipments.errors.not_sent'), $e->kind->value);
            }

            return;
        } catch (Throwable $e) {
            report($e);
            $this->setState($shipment, ShipmentState::Unknown, __('shipments.errors.no_answer'));

            return;
        }

        $this->accept($shipment, $receipt->reference, $receipt->trackingNumber, $receipt->cost);
    }

    /** A job that died: what left the shop is not known. */
    public function lost(int $shipmentId): void
    {
        $shipment = Shipment::query()->whereKey($shipmentId)->where('state', ShipmentState::Requested->value)->whereNotNull('requested_at')->whereNull('carrier_ref')->first();

        if ($shipment !== null) {
            $this->setState($shipment, ShipmentState::Unknown, __('shipments.errors.no_answer'));
        }
    }

    /** SH-05: an asynchronous registration, asked by `shop:delivery`; unknown after two hours. */
    public function followRegistration(Shipment $shipment): void
    {
        if ($this->erased($shipment)) {
            return;
        }

        try {
            $info = $this->info($shipment);
        } catch (CarrierFailure|CarrierRefusal) {
            $info = null;
        }

        if ($info !== null && $info->found && $info->trackingNumber !== null) {
            $this->accept($shipment, $info->reference, $info->trackingNumber, $info->cost);
        } elseif ($shipment->getAttribute('requested_at')?->lt(now()->subMinutes(self::REGISTRATION_MINUTES))) {
            $this->setState($shipment, ShipmentState::Unknown, __('shipments.errors.registration_timeout'));
        }
    }

    /**
     * «Проверить у службы» (SH-05) for an unknown outcome.
     *
     * @throws SalesException
     * @throws AuthorizationException
     */
    public function resolve(Shipment $shipment, User $actor): ShipmentState
    {
        $this->authorize($actor, 'shipments.create');

        if (! $this->features->shipments() || $shipment->state !== ShipmentState::Unknown) {
            throw new SalesException(__('shipments.errors.state'));
        }

        if ($this->erased($shipment)) {
            throw new SalesException(__('shipments.errors.anonymized'));
        }

        try {
            $info = $this->info($shipment);
        } catch (CarrierRefusal $e) {
            throw new SalesException(__('shipments.errors.refused', ['reason' => $e->getMessage()]));
        } catch (CarrierFailure) {
            throw new SalesException(__('shipments.errors.no_answer'));
        }

        if (! $info->found) {
            $this->fail($shipment, __('shipments.errors.not_found_at_carrier'));
        } else {
            $this->accept($shipment, $info->reference, $info->trackingNumber, $info->cost);
        }

        return $shipment->refresh()->state;
    }

    /** Whether «Отменить отправление» is offered (SH-09). */
    public function cancellable(Shipment $shipment): bool
    {
        return $shipment->state === ShipmentState::Registered && ! $shipment->is_manual && ! $this->erased($shipment)
            && ($shipment->delivery_state === null || $shipment->delivery_state->step() === 0 || $shipment->delivery_state === DeliveryState::Unknown)
            && $this->carriers->implemented($shipment->carrier) && $this->carriers->driver($shipment->carrier)->capabilities()->cancel;
    }

    /**
     * SH-09: asked in the request; the state changes only when the service says yes.
     *
     * @throws SalesException
     * @throws AuthorizationException
     */
    public function cancel(Shipment $shipment, User $actor): void
    {
        $this->authorize($actor, 'shipments.create');

        if (! $this->features->shipments() || ! $this->cancellable($shipment)) {
            throw new SalesException(__('shipments.errors.cancel_state'));
        }

        // Claimed before the service is asked, so a double click sends one cancellation. A claim left by a dead
        // process runs out.
        $claimed = Shipment::query()->whereKey($shipment->id)->where('state', ShipmentState::Registered->value)
            ->where(fn ($query) => $query->whereNull('cancelled_at')->orWhere('cancelled_at', '<', now()->subMinutes(self::CANCEL_CLAIM_MINUTES)))
            ->update(['cancelled_at' => now()]);

        if ($claimed !== 1) {
            throw new CancellationRunning(__('shipments.errors.cancel_running'));
        }

        $release = fn () => Shipment::query()->whereKey($shipment->id)->where('state', ShipmentState::Registered->value)->update(['cancelled_at' => null]);

        try {
            $this->client->send($shipment->carrier, $this->carriers->driver($shipment->carrier)->cancelCall($this->ref($shipment)), DeliveryRequestOperation::Cancel, QuoteMode::Staff, $this->subject($shipment));
        } catch (CarrierRefusal $e) {
            $release();

            throw new SalesException(__('shipments.errors.refused', ['reason' => $e->getMessage()]));
        } catch (CarrierFailure) {
            $release();

            throw new SalesException(__('shipments.errors.no_answer'));
        } catch (Throwable $e) {
            $release();

            throw $e;
        }

        try {
            DB::transaction(function () use ($shipment, $actor): void {
                Order::withTrashed()->whereKey($shipment->order_id)->lockForUpdate()->first();
                $locked = Shipment::query()->whereKey($shipment->id)->lockForUpdate()->first();

                if ($locked === null || $locked->state !== ShipmentState::Registered) {
                    return;
                }

                $locked->forceFill(['state' => ShipmentState::Cancelled, 'cancelled_at' => now(), 'tracking_stopped_at' => now(), 'next_check_at' => null, 'problem' => null, 'problem_at' => null])->save();
                $this->orders->setShipmentTracking($locked->order_id, $locked->carrier, null, $actor, erasing: $locked->tracking_number);
            }, 3);
        } catch (Throwable $e) {
            // The service has cancelled and the shop could not write it down: the staff has to see that.
            report($e);
            $release();
            $this->notifier->problem($shipment->refresh(), ShipmentProblem::CancelFailed);

            throw new SalesException(__('shipments.errors.cancel_not_saved'));
        }

        $this->labels->delete($shipment->refresh());
    }

    /** SH-09: with «Отменить отправление у службы» ticked while the order is cancelled; never blocks the cancellation. */
    public function cancelWithOrder(Order $order, User $actor): bool
    {
        $shipment = $this->activeFor($order);

        if ($shipment === null || $shipment->is_manual || $order->isErased()) {
            return true;
        }

        try {
            $this->cancel($shipment, $actor);

            return true;
        } catch (CancellationRunning) {
            // The other request reports its own outcome.
            return true;
        } catch (SalesException|AuthorizationException) {
            $this->notifier->problem($shipment, ShipmentProblem::CancelFailed);

            return false;
        }
    }

    /** SH-09: a draft or refused row goes without asking the service. */
    public function remove(Shipment $shipment, User $actor): void
    {
        $this->authorize($actor, 'shipments.create');

        if (! $this->features->shipments()) {
            throw new SalesException(__('shipments.errors.state'));
        }

        Shipment::query()->whereKey($shipment->id)->whereIn('state', [ShipmentState::Draft->value, ShipmentState::Failed->value])->delete();
    }

    /**
     * The rows of orders that are deleted for good (demo data): the key to orders forbids leaving them.
     *
     * @param  list<int>  $orderIds
     */
    public function purgeForOrders(array $orderIds): void
    {
        foreach (Shipment::query()->whereIn('order_id', $orderIds)->get() as $shipment) {
            $this->labels->delete($shipment);
            $shipment->delete();
        }
    }

    /**
     * NF-133: the number, the reference, texts, events and labels lead to the person.
     *
     * @param  list<int>  $orderIds
     */
    public function anonymize(array $orderIds): void
    {
        // A locking read: under REPEATABLE READ a plain one would not see what a registration committed while the
        // anonymization waited for the order.
        foreach (Shipment::query()->whereIn('order_id', $orderIds)->lockForUpdate()->get() as $shipment) {
            $shipment->events()->delete();
            $this->labels->delete($shipment);
            $shipment->forceFill([
                'tracking_number' => null, 'carrier_ref' => null, 'pickup_point_code' => null, 'error_text' => null, 'carrier_comment' => null,
                'carrier_status_text' => null, 'notify_customer' => false, 'next_check_at' => null,
                'tracking_stopped_at' => $shipment->tracking_stopped_at ?? now(),
            ])->save();
        }
    }

    public function ref(Shipment $shipment): ShipmentRef
    {
        $at = $shipment->getAttribute('registered_at') ?? $shipment->getAttribute('requested_at') ?? $shipment->getAttribute('created_at');

        return new ShipmentRef(
            $shipment->uuid,
            $shipment->carrier_ref,
            $shipment->tracking_number,
            Order::withTrashed()->whereKey($shipment->order_id)->value('number'),
            $at === null ? null : DateTimeImmutable::createFromInterface($at),
        );
    }

    /** What is sent (NF-132); null when the order can no longer be sent. */
    public function buildRequest(Shipment $shipment): ?ShipmentRequest
    {
        $order = Order::query()->with('items')->find($shipment->order_id);
        $row = $order === null ? null : $this->delivery($order);

        if ($order === null || $row === null || $shipment->service === null || $order->status === OrderStatus::Cancelled
            || $order->customer_phone === '' || ! $this->features->shipmentsWith($shipment->carrier)) {
            return null;
        }

        $destination = Destination::make($row->region_code, $row->city, $row->postal_code);

        if ($destination === null) {
            return null;
        }

        $config = $this->carriers->config($shipment->carrier);
        $pickup = $shipment->service === CarrierService::Pickup;

        return new ShipmentRequest(
            uuid: $shipment->uuid,
            orderNumber: $order->number,
            service: $shipment->service,
            tariffCode: $shipment->getAttribute('tariff_code'),
            origin: new Place($config->originRegion, $config->originCity, $config->originPostal === '' ? null : $config->originPostal),
            destination: $this->place($shipment->carrier->value, $destination),
            pickupPointCode: $shipment->pickup_point_code,
            address: $pickup ? null : $order->delivery_address,
            recipientName: $order->customer_name,
            recipientPhone: (string) (PhoneNormalizer::normalize($order->customer_phone) ?? $order->customer_phone),
            recipientEmail: $config->sendEmail ? $order->customer_email : null,
            weightG: (int) $shipment->weight_g,
            lengthMm: (int) $shipment->getAttribute('length_mm'),
            widthMm: (int) $shipment->getAttribute('width_mm'),
            heightMm: (int) $shipment->getAttribute('height_mm'),
            declaredValue: Money::fromRubles($shipment->declared_value ?? '0'),
            codAmount: Money::fromRubles($shipment->cod_amount),
            items: array_values($order->items->map(fn (OrderItem $item): array => ['name' => $item->displayName(), 'qty' => $item->qty, 'price' => Money::fromRubles($item->price ?? '0')])->all()),
            comment: $shipment->getAttribute('carrier_comment'),
        );
    }

    /**
     * SH-06, SH-11: the service gave a reference; with a number the shipment is registered and, on the working contour,
     * the order gets the number.
     */
    private function accept(Shipment $shipment, ?string $reference, ?string $number, ?int $cost): void
    {
        $reference = $this->reference($reference);
        $number = $this->reference($number);
        $extra = array_filter(['carrier_ref' => $reference, 'carrier_cost' => $cost === null ? null : Money::toRubles($cost)], fn (mixed $v): bool => $v !== null);

        DB::transaction(function () use ($shipment, $number, $extra): void {
            $order = Order::withTrashed()->whereKey($shipment->order_id)->lockForUpdate()->first();
            $locked = Shipment::query()->whereKey($shipment->id)->lockForUpdate()->first();

            // NF-133: an order anonymized meanwhile gets nothing back.
            if ($order === null || $order->isErased() || $locked === null || ! in_array($locked->state, [ShipmentState::Requested, ShipmentState::Unknown], true)) {
                return;
            }

            if ($number === null) {
                // The registration still runs at the service (SH-05); an unknown outcome is waited for again.
                if ($locked->state === ShipmentState::Unknown) {
                    $locked->forceFill(['state' => ShipmentState::Requested, 'requested_at' => now()]);
                }

                $locked->forceFill($extra + ['error_text' => null])->save();

                return;
            }

            $locked->forceFill($extra + [
                'state' => ShipmentState::Registered, 'tracking_number' => $number, 'registered_at' => now(),
                'next_check_at' => now()->addMinutes(10), 'error_text' => null, 'error_code' => null,
            ])->save();

            // SH-06: only now the number typed by hand gives way; a refused registration leaves its row as it was.
            Shipment::query()->where('order_id', $order->id)->where('is_manual', true)->where('state', ShipmentState::Registered->value)
                ->whereKeyNot($locked->id)
                ->update(['state' => ShipmentState::Cancelled->value, 'cancelled_at' => now(), 'tracking_stopped_at' => now(), 'next_check_at' => null]);

            $actor = $locked->getAttribute('created_by') === null ? null : User::query()->find($locked->getAttribute('created_by'));
            // A parcel of the test contour does not exist: the order does not get its number (SH-11).
            if ($locked->environment === ShipmentEnvironment::Production && app(OrderDeskSettings::class)->tracking_enabled) {
                $this->orders->setShipmentTracking($order->id, $locked->carrier, $number, $actor, (bool) $locked->getAttribute('notify_customer'));
            }

            app(AuditLogger::class)->record(AuditAction::ShipmentRegistered, $actor, $order, ['number' => $order->number, 'carrier' => $locked->carrier->value]);
        });
    }

    private function info(Shipment $shipment): ShipmentInfo
    {
        return $this->client->send($shipment->carrier, $this->carriers->driver($shipment->carrier)->shipmentCall($this->ref($shipment)), DeliveryRequestOperation::Info, QuoteMode::Staff, $this->subject($shipment));
    }

    /** DL-14 */
    private function subject(Shipment $shipment): JournalSubject
    {
        return new JournalSubject($shipment->order_id, $shipment->id);
    }

    /** An identifier of a service is untrusted text (NF-131). */
    private function reference(?string $value): ?string
    {
        $value = $value === null ? '' : mb_substr(trim((string) preg_replace('/[^A-Za-z0-9\-_.]+/', '', $value)), 0, 64);

        return $value === '' ? null : $value;
    }

    private function fail(Shipment $shipment, string $text, ?string $code = null): void
    {
        $this->setState($shipment, ShipmentState::Failed, $text, $code);
    }

    private function setState(Shipment $shipment, ShipmentState $state, string $text, ?string $code = null): void
    {
        // A text of the service may name the person (NF-133).
        $text = $this->erased($shipment) ? null : mb_substr(strip_tags($text), 0, 300);

        Shipment::query()->whereKey($shipment->id)->whereIn('state', [ShipmentState::Requested->value, ShipmentState::Unknown->value])
            ->update(['state' => $state->value, 'error_text' => $text, 'error_code' => $code]);
    }

    public function erased(Shipment $shipment): bool
    {
        return Order::withTrashed()->find($shipment->order_id)?->isErased() ?? true;
    }

    private function destination(?OrderDelivery $row, ShipmentData $data): ?Destination
    {
        return $row === null || $this->typesDestination($row) ? $data->destination : Destination::make($row->region_code, $row->city, $row->postal_code);
    }

    /** SH-07: cash on delivery with this service — the driver can and the setting allows; the form and the checks ask here. */
    public function takesCod(CarrierCode $code): bool
    {
        return $this->carriers->implemented($code) && $this->carriers->driver($code)->capabilities()->cashOnDelivery
            && $this->carriers->config($code)->cashOnDelivery;
    }

    private function point(?OrderDelivery $row, ShipmentData $data, Destination $destination): ?PickupPoint
    {
        return $this->features->pickup() ? $this->points->find($data->pickupPointId ?? $row?->pickup_point_id, $data->carrier, $destination) : null;
    }

    private function parcelOf(ShipmentData $data): ?Parcel
    {
        foreach ([$data->weightG, $data->lengthMm, $data->widthMm, $data->heightMm] as $value) {
            if ($value === null || $value < 1 || $value > 1_000_000) {
                return null;
            }
        }

        return new Parcel((int) $data->weightG, (int) $data->lengthMm, (int) $data->widthMm, (int) $data->heightMm, false);
    }

    private function place(string $carrier, Destination $destination): Place
    {
        $code = $this->cities->carriersOf($destination->regionCode, $destination->cityKey)[$carrier] ?? '';

        return new Place($destination->regionCode, $destination->city, $destination->postalCode, $code === '' ? null : $code);
    }

    private function changePoint(Order $order, OrderDelivery $row, PickupPoint $point, User $actor): void
    {
        $old = $row->pickup_point['address'] ?? null;
        $this->recorder->replacePoint($order, $point);
        OrderChange::query()->create([
            'order_id' => $order->id, 'batch_uuid' => (string) Str::uuid(), 'kind' => OrderChangeKind::Delivery,
            'field' => 'pickup_point', 'old_value' => $old, 'new_value' => $point->address, 'user_id' => $actor->id, 'created_at' => now(),
        ]);
        $order->delivery_address = $this->points->addressLine($point);
        $order->version = (int) $order->version + 1;
        $order->updated_by_user_id = $actor->id;
        $order->save();
    }

    private function authorize(User $actor, string $permission): void
    {
        if (! $this->permissions->allows($actor, $permission)) {
            throw new AuthorizationException;
        }
    }
}
