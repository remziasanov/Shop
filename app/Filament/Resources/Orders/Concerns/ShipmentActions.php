<?php

declare(strict_types=1);

namespace App\Filament\Resources\Orders\Concerns;

use App\Enums\CarrierCode;
use App\Enums\CarrierService;
use App\Enums\DeclaredValue;
use App\Enums\ShipmentEnvironment;
use App\Enums\ShipmentState;
use App\Exceptions\SalesException;
use App\Exceptions\ShipmentException;
use App\Models\Order;
use App\Models\PickupPoint;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Delivery\CarrierDataDisclosure;
use App\Services\Delivery\Carriers\CarrierManager;
use App\Services\Delivery\DeliveryFeatures;
use App\Services\Delivery\DeliveryTerm;
use App\Services\Delivery\Destination;
use App\Services\Delivery\Measure;
use App\Services\Delivery\PickupPointSearch;
use App\Services\Delivery\Regions;
use App\Services\Delivery\Shipments\ShipmentData;
use App\Services\Delivery\Shipments\ShipmentLabels;
use App\Services\Delivery\Shipments\ShipmentNotifier;
use App\Services\Delivery\Shipments\ShipmentService;
use App\Services\Delivery\Shipments\ShipmentTracker;
use App\Services\Users\PermissionService;
use App\Support\Money;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * SH-03…SH-10: the «Отправление» actions of the order card. Every one checks the right again when it runs; the work is in
 * the services of `App\Services\Delivery\Shipments`.
 */
trait ShipmentActions
{
    private function shipmentActions(): ActionGroup
    {
        return ActionGroup::make([
            $this->createShipmentAction(),
            $this->shipmentStep('shipment_label_get', 'label_get', 'shipments.view',
                fn (Shipment $s): bool => app(ShipmentLabels::class)->supported($s) && $s->getAttribute('label_path') === null,
                function (Shipment $s): string {
                    app(ShipmentLabels::class)->request($s);

                    return __('shipments.messages.label_queued');
                }),
            Action::make('shipment_label')
                ->label(__('shipments.actions.label'))
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->visible(fn (): bool => $this->mayShipment('shipments.view') && $this->shipment()?->getAttribute('label_path') !== null)
                ->url(fn (): ?string => $this->shipment() === null ? null : route('admin.shipments.label', $this->shipment())),
            $this->shipmentStep('shipment_resolve', 'resolve', 'shipments.create',
                fn (Shipment $s): bool => $s->state === ShipmentState::Unknown,
                fn (Shipment $s, User $actor): string => __('shipments.messages.resolved', ['state' => app(ShipmentService::class)->resolve($s, $actor)->label()])),
            $this->shipmentStep('shipment_check', 'check', 'shipments.view',
                fn (Shipment $s): bool => $s->state === ShipmentState::Registered && app(DeliveryFeatures::class)->trackingOf($s->carrier),
                function (Shipment $s, User $actor): string {
                    app(ShipmentTracker::class)->checkNow($s, $actor);

                    return __('shipments.messages.checked');
                }),
            $this->shipmentStep('shipment_problem', 'problem_done', 'shipments.create',
                fn (Shipment $s): bool => $s->problem !== null && $s->getAttribute('problem_resolved_at') === null,
                function (Shipment $s): string {
                    app(ShipmentNotifier::class)->resolve($s);

                    return __('shipments.messages.checked');
                }),
            $this->shipmentStep('shipment_cancel', 'cancel', 'shipments.create',
                fn (Shipment $s): bool => app(DeliveryFeatures::class)->shipments() && app(ShipmentService::class)->cancellable($s),
                function (Shipment $s, User $actor): string {
                    app(ShipmentService::class)->cancel($s, $actor);

                    return __('shipments.messages.cancelled');
                })->requiresConfirmation()->modalDescription(__('help_actions.orders.shipment_cancel'))->color('danger'),
            $this->shipmentStep('shipment_remove', 'remove', 'shipments.create',
                fn (Shipment $s): bool => app(DeliveryFeatures::class)->shipments() && in_array($s->state, [ShipmentState::Draft, ShipmentState::Failed], true),
                function (Shipment $s, User $actor): string {
                    app(ShipmentService::class)->remove($s, $actor);

                    return __('shipments.messages.removed');
                })->requiresConfirmation()->modalDescription(__('help_actions.orders.shipment_remove')),
        ])->label(__('shipments.singular'))->icon(Heroicon::OutlinedCube)->color('gray')->button();
    }

    /** The shipment of the card; null while shipments and tracking are off. */
    private function shipment(): ?Shipment
    {
        $features = app(DeliveryFeatures::class);

        return $features->shipments() || $features->tracking() ? app(ShipmentService::class)->currentFor($this->record) : null;
    }

    private function mayShipment(string $permission): bool
    {
        $shipment = $this->shipment();

        return $shipment !== null && Gate::allows($permission === 'shipments.view' ? 'view' : 'manage', $shipment);
    }

    /**
     * @param  Closure(Shipment): bool  $visible
     * @param  Closure  $run  gets the shipment and the staff member, returns the message
     */
    private function shipmentStep(string $name, string $label, string $permission, Closure $visible, Closure $run): Action
    {
        // NF-133: nothing but «Удалить» is left for the order of an anonymized customer.
        $shown = fn (): bool => $this->mayShipment($permission) && ($name === 'shipment_remove' || ! $this->record->isErased()) && $visible($this->shipment());

        return Action::make($name)
            ->label(__('shipments.actions.'.$label))
            ->visible($shown)
            ->action(function () use ($shown, $run): void {
                $actor = $this->actor();
                abort_unless($actor !== null && $shown(), 403);

                try {
                    $message = $run($this->shipment(), $actor);
                    Notification::make()->success()->title($message)->send();
                } catch (SalesException $e) {
                    Notification::make()->warning()->title($e->getMessage())->send();
                } catch (AuthorizationException) {
                    abort(403);
                }

                $this->record->unsetRelation('cardShipment');
                $this->afterChange();
            });
    }

    private function createShipmentAction(): Action
    {
        $offered = fn (): bool => app(DeliveryFeatures::class)->shipments()
            && Gate::allows('view', $this->record)
            && app(PermissionService::class)->allows($this->actor(), 'shipments.create')
            && app(ShipmentService::class)->offers($this->record);

        return Action::make('create_shipment')
            ->label(__('shipments.actions.create'))
            ->icon(Heroicon::OutlinedTruck)
            ->visible($offered)
            ->modalSubmitActionLabel(__('shipments.actions.submit'))
            ->fillForm(fn (): array => $this->shipmentDefaults())
            ->schema(fn (): array => $this->shipmentForm())
            ->action(function (array $data) use ($offered): void {
                $actor = $this->actor();
                abort_unless($actor !== null && $offered(), 403);

                try {
                    app(ShipmentService::class)->request($this->record->id, $this->shipmentData($data), $actor);
                } catch (ShipmentException $e) {
                    $messages = [];

                    foreach ($e->errors as $field => $message) {
                        $messages['mountedActions.0.data.'.$field] = $message;
                    }

                    Notification::make()->danger()->title($e->getMessage())->send();

                    throw ValidationException::withMessages($messages);
                } catch (SalesException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();

                    return;
                }

                $this->record->unsetRelation('cardShipment');
                $this->afterChange();
                Notification::make()->success()->title(__('shipments.messages.requested'))->send();
            });
    }

    /**
     * @return array<string, mixed>
     */
    private function shipmentDefaults(): array
    {
        $service = app(ShipmentService::class);
        $row = $service->delivery($this->record);
        $parcel = $service->parcel($this->record);
        $carriers = $service->creatingCarriers();
        $current = $row?->carrier?->value;
        $carrier = $current !== null && isset($carriers[$current]) ? $current : array_key_first($carriers);
        $total = Money::fromRubles($this->record->total ?? '0');

        return [
            'carrier' => $carrier,
            'service' => $row?->service->value ?? CarrierService::Courier->value,
            'tariff' => $row?->tariff_code,
            'region' => $row?->region_code,
            'city' => $row?->city,
            'postal' => $row?->postal_code,
            'pickup_point' => $row?->pickup_point_id,
            'weight' => Measure::kgFromGrams($parcel->weightG),
            'length' => Measure::cmFromMm($parcel->lengthMm),
            'width' => Measure::cmFromMm($parcel->widthMm),
            'height' => Measure::cmFromMm($parcel->heightMm),
            'declared_value' => Money::toRubles($this->declaredDefault($carrier, $total)),
            'cod' => Money::toRubles($service->defaultCod($this->record)),
            'comment' => null,
            'notify' => false,
        ];
    }

    /** DL-04: the declared value rule of the service. */
    private function declaredDefault(?string $carrier, int $total): int
    {
        $code = CarrierCode::tryFrom((string) $carrier);

        return $code === null || app(CarrierManager::class)->config($code)->declaredValue === DeclaredValue::None
            ? 0
            : min($total, app(ShipmentService::class)->itemsTotal($this->record));
    }

    /**
     * @return list<Component>
     */
    private function shipmentForm(): array
    {
        $order = $this->record;
        $row = app(ShipmentService::class)->delivery($order);
        // R2: typed here while the order has no destination of its own.
        $types = app(ShipmentService::class)->typesDestination($row);
        $money = 'regex:/^\d{1,10}([.,]\d{1,2})?$/';
        $carrierOf = fn (Get $get): ?CarrierCode => CarrierCode::tryFrom((string) $get('carrier'));
        $pickup = fn (Get $get): bool => $get('service') === CarrierService::Pickup->value;

        return [
            Select::make('carrier')->label(__('shipments.fields.carrier'))->helperText(__('shipments.hints.carrier'))->options(fn (): array => app(ShipmentService::class)->creatingCarriers())->required()->live()->native(false),
            Select::make('service')->label(__('shipments.fields.service'))->helperText(__('shipments.hints.service'))->options(array_combine(array_column(CarrierService::cases(), 'value'), array_map(fn (CarrierService $s): string => $s->label(), CarrierService::cases())))->required()->live()->native(false),
            TextInput::make('tariff')->label(__('shipments.fields.tariff'))->helperText(__('shipments.hints.tariff'))->maxLength(40),
            Select::make('region')->label(__('shipments.fields.region'))->helperText(__('shipments.hints.region'))->options(fn (): array => Regions::options())->searchable()->native(false)->live()->visible($types),
            TextInput::make('city')->label(__('shipments.fields.city'))->maxLength(Destination::MAX_CITY)->live(onBlur: true)->visible($types),
            TextInput::make('postal')->label(__('shipments.fields.postal'))->helperText(__('shipments.hints.postal'))->maxLength(6)->visible($types),
            Text::make(fn (): string => implode(', ', array_filter([Regions::name($row?->region_code), $row?->city, $row?->postal_code, $order->delivery_address])))->visible(! $types),
            Select::make('pickup_point')
                ->label(__('shipments.fields.pickup_point'))->helperText(__('shipments.hints.pickup_point'))
                ->searchable()
                ->native(false)
                ->options(fn (Get $get): array => $this->pointOptions($get, ''))
                ->getSearchResultsUsing(fn (Get $get, string $search): array => $this->pointOptions($get, $search))
                ->getOptionLabelUsing(fn (mixed $value): ?string => is_numeric($value) ? PickupPoint::query()->find((int) $value)?->address : null)
                ->visible($pickup),
            TextInput::make('weight')->label(__('shipments.fields.weight'))->required()
                ->helperText(fn (): string => app(ShipmentService::class)->parcel($order)->estimated ? __('shipments.hints.weight') : __('shipments.hints.weight_unit')),
            TextInput::make('length')->label(__('shipments.fields.length'))->helperText(__('shipments.hints.side'))->required(),
            TextInput::make('width')->label(__('shipments.fields.width'))->required(),
            TextInput::make('height')->label(__('shipments.fields.height'))->required(),
            TextInput::make('declared_value')->label(__('shipments.fields.declared_value'))->helperText(__('shipments.hints.declared_value'))->required()->rule($money),
            TextInput::make('cod')->label(__('shipments.fields.cod'))->helperText(__('shipments.hints.cod'))->required()->rule($money)
                ->disabled(fn (): bool => ! app(PermissionService::class)->allows($this->actor(), 'orders.payment'))
                ->dehydrated()
                ->visible(function (Get $get) use ($carrierOf): bool {
                    $code = $carrierOf($get);

                    return $code !== null && app(ShipmentService::class)->takesCod($code);
                }),
            Text::make(function (Get $get) use ($order, $carrierOf): string {
                $code = $carrierOf($get);
                $email = $code !== null && app(CarrierManager::class)->config($code)->sendEmail ? $order->customer_email : null;

                return __('shipments.fields.recipient').': '.implode(', ', array_filter([$order->customer_name, $order->customer_phone, $email]));
            }),
            Textarea::make('comment')->label(__('shipments.fields.comment'))->helperText(__('shipments.hints.comment'))->maxLength(ShipmentService::COMMENT_LENGTH)->rows(2),
            Checkbox::make('notify')->label(__('shipments.fields.notify'))->helperText(__('shipments.hints.notify')),
            Actions::make([
                Action::make('quote_shipment')
                    ->label(__('shipments.actions.quote'))
                    ->action(function (Get $get): void {
                        $actor = $this->actor();
                        abort_if($actor === null, 403);

                        try {
                            $quotes = app(ShipmentService::class)->quote($this->record, $this->shipmentData($this->quoteState($get)), $actor);
                        } catch (SalesException $e) {
                            Notification::make()->warning()->title($e->getMessage())->send();

                            return;
                        }

                        $lines = array_map(fn ($quote): string => __('shipments.form.quote_line', ['name' => $quote->tariffName, 'price' => Money::format($quote->price), 'term' => DeliveryTerm::format($quote->daysMin, $quote->daysMax) ?? '—']), $quotes);
                        Notification::make()->success()->title($lines === [] ? __('shipments.form.quote_none') : implode('; ', $lines))->send();
                    }),
            ]),
            // NF-132: what the service gets.
            Text::make(function (Get $get) use ($carrierOf): string {
                $code = $carrierOf($get);
                $email = $code !== null && app(CarrierManager::class)->config($code)->sendEmail;

                return __('shipments.form.summary').': '.mb_strtolower(implode(', ', CarrierDataDisclosure::shipmentLabels($email))).'.';
            }),
            // SH-11.
            Text::make(function (Get $get) use ($carrierOf): string {
                $code = $carrierOf($get);

                return $code === null ? '' : __(app(CarrierManager::class)->config($code)->environment === ShipmentEnvironment::Production ? 'shipments.form.production' : 'shipments.form.test');
            })->color('warning'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function quoteState(Get $get): array
    {
        $state = [];

        foreach (['carrier', 'service', 'tariff', 'region', 'city', 'postal', 'pickup_point', 'weight', 'length', 'width', 'height', 'declared_value'] as $field) {
            $state[$field] = $get($field);
        }

        return $state;
    }

    /**
     * @return array<int, string>
     */
    private function pointOptions(Get $get, string $search): array
    {
        $carrier = CarrierCode::tryFrom((string) $get('carrier'));
        $row = app(ShipmentService::class)->delivery($this->record);
        $destination = app(ShipmentService::class)->typesDestination($row)
            ? Destination::make($get('region'), $get('city'), $get('postal'))
            : Destination::make($row?->region_code, $row?->city, $row?->postal_code);

        if ($carrier === null || $destination === null || ! app(DeliveryFeatures::class)->pickup()) {
            return [];
        }

        return app(PickupPointSearch::class)->list($carrier, $destination, $search, 50)['points']
            ->mapWithKeys(fn (PickupPoint $point): array => [$point->id => $point->address.' — '.$point->name])->all();
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws SalesException
     */
    private function shipmentData(array $data): ShipmentData
    {
        $measure = function (string $field, Closure $convert) use ($data): ?int {
            try {
                return $convert((string) ($data[$field] ?? ''));
            } catch (InvalidArgumentException) {
                return null;
            }
        };
        $money = fn (string $field): int => preg_match('/^\d{1,10}([.,]\d{1,2})?$/', trim((string) ($data[$field] ?? '0'))) === 1
            ? Money::fromRubles(str_replace(',', '.', trim((string) ($data[$field] ?? '0'))))
            : -1;
        $carrier = CarrierCode::tryFrom((string) ($data['carrier'] ?? ''));
        $service = CarrierService::tryFrom((string) ($data['service'] ?? ''));

        if ($carrier === null || $service === null) {
            throw new ShipmentException(['carrier' => __('shipments.errors.carrier_off')]);
        }

        return new ShipmentData(
            carrier: $carrier,
            service: $service,
            tariffCode: trim((string) ($data['tariff'] ?? '')) ?: null,
            destination: Destination::make($data['region'] ?? null, $data['city'] ?? null, $data['postal'] ?? null),
            pickupPointId: is_numeric($data['pickup_point'] ?? null) ? (int) $data['pickup_point'] : null,
            weightG: $measure('weight', Measure::gramsFromKg(...)),
            lengthMm: $measure('length', Measure::mmFromCm(...)),
            widthMm: $measure('width', Measure::mmFromCm(...)),
            heightMm: $measure('height', Measure::mmFromCm(...)),
            declaredValue: $money('declared_value'),
            codAmount: array_key_exists('cod', $data) ? $money('cod') : 0,
            comment: $data['comment'] ?? null,
            notifyCustomer: (bool) ($data['notify'] ?? false),
        );
    }
}
