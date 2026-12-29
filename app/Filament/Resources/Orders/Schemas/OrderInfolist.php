<?php

declare(strict_types=1);

namespace App\Filament\Resources\Orders\Schemas;

use App\Enums\CarrierCode;
use App\Enums\ConsentSource;
use App\Enums\DeliveryKind;
use App\Enums\GiftCertificateStatus;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentKind;
use App\Enums\PriceSource;
use App\Enums\ReturnState;
use App\Enums\ShipmentEnvironment;
use App\Enums\ShipmentState;
use App\Enums\StatusChangeSource;
use App\Enums\StockDocumentStatus;
use App\Enums\TelegramMessageKind;
use App\Filament\Resources\GiftCertificates\GiftCertificateResource;
use App\Filament\Resources\OrderReturns\OrderReturnResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Orders\Tables\OrdersTable;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\PromoCodes\PromoCodeResource;
use App\Filament\Resources\PromoLinks\PromoLinkResource;
use App\Filament\Support\TagControls;
use App\Models\Order;
use App\Models\OrderDelivery;
use App\Models\OrderDiscount;
use App\Models\OrderItem;
use App\Models\OrderItemComponent;
use App\Models\OrderPayment;
use App\Models\OrderReturn;
use App\Models\OrderStatusHistory;
use App\Models\Shipment;
use App\Models\ShipmentEvent;
use App\Services\Analytics\TrafficSource;
use App\Services\B2b\Credit\CreditDebt;
use App\Services\B2b\Credit\CreditService;
use App\Services\Delivery\Carriers\CarrierManager;
use App\Services\Delivery\DeliveryFeatures;
use App\Services\Delivery\DeliveryTerm;
use App\Services\Delivery\Measure;
use App\Services\Delivery\OrderWeight;
use App\Services\Delivery\Regions;
use App\Services\Delivery\Shipments\ShipmentService;
use App\Services\Orders\PaymentLedger;
use App\Services\Orders\PaymentSummary;
use App\Services\Orders\TrackingLink;
use App\Services\Returns\ReturnPresenter;
use App\Services\Users\PermissionService;
use App\Settings\OrderDeskSettings;
use App\Settings\WarehouseSettings;
use App\Support\Money;
use App\Support\OrderTenderLines;
use Closure;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Request card (OR-03): customer, items with price snapshot, delivery, totals, comments, status history, consent.
 */
final class OrderInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make(__('admin_orders.view.section_main'))
                    ->columns(['default' => 1, 'md' => 3])
                    ->schema([
                        TextEntry::make('number')->label(__('admin_orders.view.number'))->weight('bold')->copyable(),
                        TextEntry::make('type')
                            ->label(__('admin_orders.view.type'))
                            ->badge()
                            ->color('gray')
                            ->formatStateUsing(fn (OrderType|string $state): string => ($state instanceof OrderType ? $state : OrderType::from($state))->label()),
                        TextEntry::make('status')
                            ->label(__('admin_orders.view.status'))
                            ->badge()
                            ->color(fn (OrderStatus|string $state): string => ($state instanceof OrderStatus ? $state : OrderStatus::from($state))->color())
                            ->formatStateUsing(fn (OrderStatus|string $state, Order $record): string => ($state instanceof OrderStatus ? $state : OrderStatus::from($state))->label($record->type)),
                        TextEntry::make('created_at')->label(__('admin_orders.view.created_at'))->dateTime('d.m.Y H:i'),
                        TagControls::entry(),
                        // RT-07: its own axis next to the status.
                        TextEntry::make('return_state')
                            ->label(__('returns.fields.return_state'))
                            ->badge()
                            ->color('warning')
                            ->formatStateUsing(fn (ReturnState|string $state): string => ($state instanceof ReturnState ? $state : ReturnState::from($state))->label())
                            ->visible(fn (Order $record): bool => app(WarehouseSettings::class)->returns_enabled && $record->return_state !== ReturnState::None),
                        TextEntry::make('channel')
                            ->label(__('pwa.admin.channel'))
                            ->badge()
                            ->color(fn (OrderChannel|string $state): string => ($state instanceof OrderChannel ? $state : OrderChannel::from($state))->color())
                            ->formatStateUsing(fn (OrderChannel|string $state): string => ($state instanceof OrderChannel ? $state : OrderChannel::from($state))->label()),
                        // DO-12: an order entered by the shop, who entered it and where it came from.
                        TextEntry::make('manual_order')
                            ->hiddenLabel()
                            ->state(fn (): string => __('order_desk.manual.view.created_manually'))
                            ->badge()
                            ->color('warning')
                            ->visible(fn (Order $record): bool => $record->channel === OrderChannel::Manual),
                        TextEntry::make('created_by_user_id')
                            ->label(__('order_desk.manual.view.created_by'))
                            ->state(fn (Order $record): string => $record->createdBy->name ?? '—')
                            ->visible(fn (Order $record): bool => $record->channel === OrderChannel::Manual),
                        TextEntry::make('manual_source')
                            ->label(__('order_desk.manual.view.source'))
                            ->placeholder('—')
                            ->visible(fn (Order $record): bool => $record->channel === OrderChannel::Manual),
                        // RP-12: only with the responsible manager interface.
                        TextEntry::make('manager_id')
                            ->label(__('order_desk.manager.field'))
                            ->state(fn (Order $record): string => $record->manager->name ?? __('order_desk.manager.none'))
                            ->visible(fn (): bool => app(OrderDeskSettings::class)->manager_field_enabled),
                        TextEntry::make('reserved_until')
                            ->label(__('admin_orders.view.reserved_until'))
                            ->dateTime('d.m.Y H:i')
                            ->color(fn (Order $record): ?string => OrdersTable::isUrgent($record) ? 'danger' : null)
                            ->visible(fn (Order $record): bool => $record->type === OrderType::Reservation),
                        TextEntry::make('desired_date')
                            ->label(__('admin_orders.view.desired_date'))
                            ->date('d.m.Y')
                            ->placeholder('—')
                            ->visible(fn (Order $record): bool => $record->type === OrderType::Reservation),
                        // MR-12: the other request of the same checkout.
                        TextEntry::make('related_order_id')
                            ->label(__('admin_orders.view.related'))
                            ->state(fn (Order $record): ?string => $record->relatedOrder === null ? null : $record->relatedOrder->type->label().' '.$record->relatedOrder->number)
                            ->url(fn (Order $record): ?string => $record->relatedOrder === null ? null : OrderResource::getUrl('view', ['record' => $record->relatedOrder]))
                            ->visible(fn (Order $record): bool => $record->relatedOrder !== null),
                        TextEntry::make('reserved_via_cart')
                            ->label(__('admin_orders.view.reserved_via_cart'))
                            ->state(fn (): string => __('admin_orders.view.reserved_via_cart_value'))
                            ->badge()
                            ->color('gray')
                            ->visible(fn (Order $record): bool => $record->reserved_via_cart),
                    ]),

                Section::make(__('admin_orders.view.section_customer'))
                    ->columns(['default' => 1, 'md' => 3])
                    ->schema([
                        TextEntry::make('customer_name')->label(__('admin_orders.view.name')),
                        // CO-09.
                        TextEntry::make('company')
                            ->label(__('b2b.companies.admin.column'))
                            ->state(fn (Order $record): ?string => $record->companyName())
                            ->visible(fn (Order $record): bool => $record->companyName() !== null),
                        TextEntry::make('customer_phone')
                            ->label(__('admin_orders.view.phone'))
                            // MB-14: a clearly tappable call link on a phone.
                            ->color('primary')
                            ->icon(Heroicon::OutlinedPhone)
                            ->extraAttributes(['class' => 'min-h-11 items-center'])
                            ->url(fn (Order $record): string => 'tel:'.$record->customer_phone),
                        TextEntry::make('phone_verified')
                            ->label(__('phone_verification.badge'))
                            ->state(fn (Order $record): string => $record->phone_verified ? __('phone_verification.screen.verified') : __('phone_verification.not_verified'))
                            ->badge()
                            ->color(fn (Order $record): string => $record->phone_verified ? 'success' : 'gray'),
                        TextEntry::make('whatsapp')
                            ->label(__('admin_orders.view.whatsapp'))
                            ->state(fn (Order $record): string => '+'.self::digits($record))
                            ->url(fn (Order $record): string => 'https://wa.me/'.self::digits($record))
                            ->openUrlInNewTab(),
                        TextEntry::make('telegram')
                            ->label(__('admin_orders.view.telegram'))
                            ->state(fn (Order $record): string => '+'.self::digits($record))
                            ->url(fn (Order $record): string => 'https://t.me/+'.self::digits($record))
                            ->openUrlInNewTab(),
                        // GP-12: the group the prices of the order were taken from (snapshot).
                        TextEntry::make('customer_group_name')
                            ->label(__('admin_group_prices.order.group'))
                            ->visible(fn (Order $record): bool => $record->customer_group_name !== null && $record->customer_group_name !== ''),
                        TextEntry::make('customer_email')
                            ->label(__('admin_orders.view.email'))
                            ->placeholder('—')
                            ->url(fn (Order $record): ?string => $record->customer_email === null ? null : 'mailto:'.$record->customer_email),
                        TextEntry::make('consent_at')
                            ->label(__('admin_orders.view.consent'))
                            ->state(fn (Order $record): string => self::consent($record)),
                        // AG-11: the level the customer confirmed at checkout; hidden for orders without restricted products.
                        TextEntry::make('age_confirmed_level')
                            ->hiddenLabel()
                            ->badge()
                            ->color('danger')
                            ->columnSpanFull()
                            ->state(fn (Order $record): string => __('age_gate.admin.order_confirmed', [
                                'level' => $record->age_confirmed_level?->badge() ?? '',
                            ]))
                            ->visible(fn (Order $record): bool => $record->age_confirmed_level !== null),
                    ]),

                Section::make(__('admin_orders.view.section_items'))
                    ->schema([
                        RepeatableEntry::make('items')
                            ->hiddenLabel()
                            // BN-37, NF-141: the compositions of all bundle lines in one query, none without a bundle.
                            ->state(function (Order $record): Collection {
                                $items = $record->items;

                                if ($items->contains(fn (OrderItem $item): bool => $item->is_bundle)) {
                                    $items->loadMissing('components');
                                }

                                return $items;
                            })
                            ->table([
                                TableColumn::make(__('admin_orders.view.sku')),
                                TableColumn::make(__('admin_orders.view.item_name')),
                                TableColumn::make(__('admin_orders.view.price'))->alignEnd(),
                                TableColumn::make(__('admin_orders.view.qty'))->alignEnd(),
                                TableColumn::make(__('admin_orders.view.line_total'))->alignEnd(),
                            ])
                            ->schema([
                                TextEntry::make('sku'),
                                TextEntry::make('name')
                                    // VR-12: the snapshot of the variant under the name: «Цвет: красный, Размер: M» and the barcode.
                                    ->html()
                                    ->formatStateUsing(function (string $state, OrderItem $record): string {
                                        $lines = array_filter([self::variantLine($record), self::priceSourceLine($record)]);

                                        return e($state).($lines === [] ? '' : '<br><span class="text-sm text-gray-500">'.e(implode(' · ', $lines)).'</span>').self::bundleLines($record);
                                    })
                                    ->url(fn (OrderItem $record): ?string => $record->product !== null && ! $record->product->trashed()
                                        ? ProductResource::getUrl('edit', ['record' => $record->product])
                                        : null),
                                TextEntry::make('price')->formatStateUsing(fn (?string $state): string => self::money($state, __('admin_orders.view.price_on_request'))),
                                TextEntry::make('qty')->formatStateUsing(fn (int $state, OrderItem $record): string => $state.' '.$record->unit),
                                TextEntry::make('total')->formatStateUsing(fn (?string $state): string => self::money($state, '—')),
                            ]),
                    ]),

                Section::make(__('admin_orders.view.section_delivery'))
                    ->columns(['default' => 1, 'md' => 3])
                    ->schema([
                        TextEntry::make('delivery_method')->label(__('admin_orders.view.delivery_method'))->placeholder('—'),
                        TextEntry::make('delivery_address')->label(__('admin_orders.view.delivery_address'))->placeholder('—'),
                        TextEntry::make('payment_method')->label(__('admin_orders.view.payment_method'))->placeholder('—'),
                        // TR-07: the delivery service and the number, once entered and while the feature is on.
                        TextEntry::make('shipping_carrier_name')
                            ->label(__('order_desk.tracking.carrier'))
                            ->placeholder('—')
                            ->visible(fn (Order $record): bool => app(TrackingLink::class)->block($record) !== null),
                        TextEntry::make('tracking_number')
                            ->label(__('order_desk.tracking.number'))
                            ->copyable()
                            ->visible(fn (Order $record): bool => app(TrackingLink::class)->block($record) !== null),
                        TextEntry::make('tracking_link')
                            ->label(__('order_desk.tracking.url'))
                            ->html()
                            ->state(fn (Order $record): string => '<a href="'.e((string) app(TrackingLink::class)->for($record)).'" target="_blank" rel="noopener noreferrer nofollow" class="text-primary-600 underline">'.e(__('order_desk.tracking.follow')).'</a>')
                            ->visible(fn (Order $record): bool => app(TrackingLink::class)->for($record) !== null),
                        ...self::deliveryDataEntries(),
                        TextEntry::make('items_total')->label(__('admin_orders.view.items_total'))->formatStateUsing(fn (?string $state): string => self::money($state, '—')),
                        TextEntry::make('delivery_price')->label(__('admin_orders.view.delivery_price'))->formatStateUsing(fn (?string $state): string => self::money($state, '—')),
                        TextEntry::make('total')->label(__('admin_orders.view.total'))->weight('bold')->formatStateUsing(fn (?string $state): string => self::money($state, '—')),
                    ]),

                self::shipmentSection(),

                self::paymentSection(),
                self::creditSection(),

                self::certificateSection(),

                self::returnsSection(),

                // PM-19: the promo code (snapshot), its discount, the manual discount and the promo link of the order.
                Section::make(__('promo_admin.order.section'))
                    ->columns(['default' => 1, 'md' => 4])
                    ->visible(fn (Order $record): bool => self::hasPromoData($record))
                    ->schema([
                        TextEntry::make('promo_code')
                            ->label(__('promo_admin.order.code'))
                            ->state(fn (Order $record): string => $record->promo_code !== null
                                ? $record->promo_code.($record->promo_code_id === null ? ' ('.__('promo_admin.order.code_deleted').')' : '')
                                : '—')
                            ->url(fn (Order $record): ?string => $record->promo_code_id !== null && $record->promoCode !== null && Gate::allows('view', $record->promoCode)
                                ? PromoCodeResource::getUrl('view', ['record' => $record->promoCode])
                                : null),
                        TextEntry::make('auto_discounts')
                            ->label(__('discounts.title'))
                            ->visible(fn (Order $record): bool => bccomp((string) $record->auto_discount, '0', 2) > 0)
                            ->state(fn (Order $record): array => $record->discounts()->get()->filter(fn (OrderDiscount $d): bool => bccomp($d->amount, '0', 2) > 0)
                                ->map(fn (OrderDiscount $d): string => $d->name.': −'.Money::format(Money::fromRubles($d->amount)))->values()->all())
                            ->listWithLineBreaks(),
                        TextEntry::make('promo_discount')
                            ->label(__('promo_admin.order.discount'))
                            ->formatStateUsing(fn (?string $state): string => self::money($state ?? '0', '—')),
                        TextEntry::make('manual_discount')
                            ->label(__('promo_admin.order.manual_discount'))
                            ->formatStateUsing(fn (?string $state): string => self::money($state ?? '0', '—')),
                        // LP-16: only for an order paid with points.
                        TextEntry::make('points_discount')
                            ->label(__('loyalty.order.paid'))
                            ->visible(fn (Order $record): bool => bccomp((string) $record->points_discount, '0', 2) > 0)
                            ->formatStateUsing(fn (?string $state): string => self::money($state ?? '0', '—')),
                        TextEntry::make('promo_link_id')
                            ->label(__('promo_admin.order.link'))
                            ->state(fn (Order $record): string => $record->promoLink !== null ? $record->promoLink->name.' (/go/'.$record->promoLink->slug.')' : '—')
                            ->url(fn (Order $record): ?string => $record->promoLink !== null && Gate::allows('view', $record->promoLink)
                                ? PromoLinkResource::getUrl('view', ['record' => $record->promoLink])
                                : null),
                    ]),

                // AN-18: where the customer first came from.
                Section::make(__('analytics.source.section'))
                    ->columns(['default' => 1, 'md' => 4])
                    ->visible(fn (Order $record): bool => $record->utm_source !== null || $record->referrer_host !== null)
                    ->schema([
                        ...array_map(
                            fn (string $column): TextEntry => TextEntry::make($column)->label(__('analytics.source.fields.'.$column))->placeholder('—'),
                            [...TrafficSource::LABELS, 'referrer_host', 'landing_path'],
                        ),
                        TextEntry::make('source_seen_at')->label(__('analytics.source.fields.source_seen_at'))->dateTime('d.m.Y H:i')->placeholder('—'),
                    ]),

                Section::make(__('admin_orders.view.section_comments'))
                    ->columns(['default' => 1, 'md' => 2])
                    ->schema([
                        TextEntry::make('customer_comment')->label(__('admin_orders.view.customer_comment'))->placeholder(__('admin_orders.view.no_comment')),
                        TextEntry::make('manager_comment')->label(__('admin_orders.view.manager_comment'))->placeholder(__('admin_orders.view.no_comment')),
                    ]),

                // TN-07: the messages sent to the customer in Telegram, in their own block.
                Section::make(__('telegram_notify.order.section'))
                    ->collapsed()
                    ->schema([
                        ViewEntry::make('telegram_customer_messages')
                            ->hiddenLabel()
                            ->view('filament.orders.telegram-customer-messages'),
                    ]),

                // TS-01: the messages about the request sent to the staff (work chat, personal chats), in their own block.
                Section::make(__('telegram_staff.admin.section'))
                    ->collapsed()
                    ->visible(fn (Order $record): bool => $record->telegramMessages()->where('kind', TelegramMessageKind::StaffNewOrder->value)->exists())
                    ->schema([
                        ViewEntry::make('telegram_staff_messages')
                            ->hiddenLabel()
                            ->view('filament.orders.telegram-staff-messages'),
                    ]),

                // OE-07: the status history and the merged «История изменений» timeline are two tabs of the card.
                Tabs::make('history')->tabs([
                    Tab::make(__('admin_orders.view.section_history'))
                        ->schema([
                            RepeatableEntry::make('statusHistory')
                                ->hiddenLabel()
                                ->table([
                                    TableColumn::make(__('admin_orders.view.history_when')),
                                    TableColumn::make(__('admin_orders.view.history_change')),
                                    TableColumn::make(__('admin_orders.view.history_who')),
                                    TableColumn::make(__('admin_orders.view.history_comment')),
                                ])
                                ->schema([
                                    TextEntry::make('created_at')->dateTime('d.m.Y H:i'),
                                    TextEntry::make('change')->state(fn (OrderStatusHistory $record): string => self::change($record)),
                                    TextEntry::make('actor')->state(fn (OrderStatusHistory $record): string => $record->source === StatusChangeSource::Delivery ? $record->source->label() : ($record->user->name ?? __('admin_orders.view.actor_system')).' ('.$record->source->label().')'),
                                    TextEntry::make('comment')->placeholder('—'),
                                ]),
                        ]),
                    Tab::make(__('order_edit.timeline.tab'))
                        ->schema([
                            ViewEntry::make('edit_log')
                                ->hiddenLabel()
                                ->view('filament.orders.change-timeline'),
                        ]),
                ])->columnSpanFull(),
            ]);
    }

    /**
     * SH-10: the «Отправление» block; hidden while the order has none or the features are off. While the service is being
     * asked the card refreshes itself every 5 seconds, for two minutes at most (SH-05).
     */
    private static function shipmentSection(): Section
    {
        $row = function (Order $record): ?Shipment {
            $features = app(DeliveryFeatures::class);

            return ($features->shipments() || $features->tracking()) && Gate::allows('viewAny', Shipment::class)
                ? app(ShipmentService::class)->currentFor($record)
                : null;
        };
        $entry = fn (string $name, Closure $state): TextEntry => TextEntry::make('shipment_'.$name)
            ->label(__('shipments.fields.'.$name))
            ->state(fn (Order $record): ?string => $row($record) === null ? null : $state($row($record), $record))
            ->placeholder('—');

        return Section::make(__('shipments.fields.section'))
            ->columns(['default' => 1, 'md' => 3])
            ->visible(fn (Order $record): bool => $row($record) !== null)
            ->extraAttributes(function (Order $record) use ($row): array {
                $shipment = $row($record);

                return $shipment?->state === ShipmentState::Requested && $shipment->getAttribute('created_at')?->gt(now()->subMinutes(2))
                    ? ['wire:poll.5s' => '$refresh']
                    : [];
            })
            ->schema([
                $entry('carrier', fn (Shipment $s): string => $s->carrier->label()),
                $entry('state', fn (Shipment $s): string => $s->state->label()
                    .($s->environment === ShipmentEnvironment::Test ? ' ('.__('shipments.fields.test').')' : '')
                    .($s->is_manual ? ' ('.__('shipments.fields.manual').')' : '')),
                $entry('number', fn (Shipment $s): ?string => $s->tracking_number),
                $entry('tariff', fn (Shipment $s): ?string => $s->getAttribute('tariff_name') ?? $s->getAttribute('tariff_code')),
                $entry('weight', fn (Shipment $s): ?string => $s->weight_g === null ? null : Measure::formatWeight($s->weight_g)),
                $entry('destination', fn (Shipment $s, Order $o): ?string => $s->pickup_point_code !== null ? ($o->delivery?->pickup_point['address'] ?? $s->pickup_point_code) : $o->delivery_address),
                $entry('cost', fn (Shipment $s): ?string => $s->carrier_cost === null ? null : self::money($s->carrier_cost, '—')),
                $entry('cod', fn (Shipment $s): string => self::money($s->cod_amount, '—')),
                // TK-06: the staff sees the text and the code of the service too.
                $entry('delivery_state', fn (Shipment $s): ?string => $s->delivery_state?->label()),
                $entry('carrier_status', fn (Shipment $s): ?string => implode(' — ', array_filter([$s->getAttribute('carrier_status_code'), $s->getAttribute('carrier_status_text')])) ?: null),
                $entry('checked_at', fn (Shipment $s): ?string => $s->getAttribute('last_checked_at')?->format('d.m.Y H:i')),
                $entry('problem', fn (Shipment $s): ?string => $s->problem !== null && $s->getAttribute('problem_resolved_at') === null ? $s->problem->label() : null)->color('danger'),
                $entry('error', fn (Shipment $s): ?string => $s->getAttribute('error_text')),
                $entry('events', fn (Shipment $s): ?string => $s->events()->reorder('happened_at', 'desc')->limit(10)->get()
                    ->map(fn (ShipmentEvent $e): string => $e->happened_at->format('d.m H:i').' '.$e->delivery_state->label().($e->place === null ? '' : ', '.$e->place))
                    ->implode('; ') ?: null)->columnSpanFull(),
                TextEntry::make('shipment_track')
                    ->label(__('shipments.actions.track'))
                    ->html()
                    ->state(fn (Order $record): string => '<a href="'.e((string) app(TrackingLink::class)->for($record)).'" target="_blank" rel="noopener noreferrer nofollow" class="text-primary-600 underline">'.e(__('shipments.actions.track')).'</a>')
                    ->visible(fn (Order $record): bool => app(TrackingLink::class)->for($record) !== null),
            ]);
    }

    /**
     * Demo data carries the test service, which a shop does not have: its name is not shown where it cannot exist
     * (DL-15).
     */
    private static function namesCarrier(?OrderDelivery $delivery): bool
    {
        return $delivery?->carrier !== null && ($delivery->carrier !== CarrierCode::Fake || app(CarrierManager::class)->implemented(CarrierCode::Fake));
    }

    /**
     * GC-16, GC-21: what the certificate paid, the link to it for those who may see certificates and the warning of a
     * voided one. Nothing is read for an order without a certificate.
     */
    private static function certificateSection(): Section
    {
        return Section::make(__('certificates.order.section'))
            ->visible(fn (Order $record): bool => $record->gift_certificate_id !== null)
            ->schema([
                TextEntry::make('tender')
                    ->hiddenLabel()
                    ->listWithLineBreaks()
                    ->state(fn (Order $record): array => array_map(fn (array $line): string => $line['label'].': '.$line['value'], OrderTenderLines::for($record))),
                TextEntry::make('certificate_link')
                    ->hiddenLabel()
                    ->state(fn (Order $record): string => __('certificates.order.link', ['number' => (string) OrderTenderLines::certificate($record)?->number]))
                    ->url(fn (Order $record): string => GiftCertificateResource::getUrl('view', ['record' => $record->gift_certificate_id]))
                    ->visible(fn (): bool => app(PermissionService::class)->allowsCurrent('gift_certificates.view')),
                TextEntry::make('certificate_voided')
                    ->hiddenLabel()
                    ->color('warning')
                    ->state(__('certificates.order.voided'))
                    ->visible(fn (Order $record): bool => OrderTenderLines::certificate($record)?->status === GiftCertificateStatus::Voided),
            ]);
    }

    /**
     * CR-05, CR-08: the term of an order with deferred payment, only while the function is on.
     */
    private static function creditSection(): Section
    {
        return Section::make(__('b2b.credit.title'))
            ->columns(['default' => 1, 'md' => 3])
            ->visible(fn (Order $record): bool => $record->credit_account_id !== null && app(CreditService::class)->enabled())
            ->schema([
                TextEntry::make('credit_term_days')->label(__('b2b.credit.term'))->placeholder('—'),
                TextEntry::make('payment_due_at')->label(__('b2b.credit.due'))->date('d.m.Y')->placeholder(__('b2b.credit.due_after_completion'))
                    ->color(fn (Order $record): ?string => CreditDebt::overdue(Order::query()->whereKey($record->id))->exists() ? 'danger' : null),
            ]);
    }

    /**
     * PS-03, PS-04: status, figures and the journal; only while payment marks are on, never for an inquiry.
     */
    private static function paymentSection(): Section
    {
        return Section::make(__('payments.title'))
            ->columns(['default' => 1, 'md' => 3])
            ->visible(fn (Order $record): bool => app(OrderDeskSettings::class)->payments_enabled && $record->type !== OrderType::Inquiry)
            ->schema([
                TextEntry::make('payment_status')
                    ->label(__('payments.fields.status'))
                    ->badge()
                    ->state(fn (Order $record): string => PaymentSummary::of($record)->notRequired() ? __('payments.not_required') : $record->payment_status->label())
                    ->color(fn (Order $record): string => $record->payment_status->color()),
                TextEntry::make('payment_figures')
                    ->label(__('payments.fields.paid_amount'))
                    // GC-16: nothing is due in money when the certificate covers the order.
                    ->visible(fn (Order $record): bool => PaymentSummary::of($record)->certificate === 0 || PaymentSummary::of($record)->total > 0)
                    ->state(fn (Order $record): string => __('payments.paid_of', [
                        'paid' => Money::format(PaymentSummary::of($record)->paid),
                        'total' => Money::format(PaymentSummary::of($record)->total),
                    ])),
                TextEntry::make('payment_rest')
                    ->hiddenLabel()
                    ->state(fn (Order $record): string => PaymentSummary::of($record)->overpaid() > 0
                        // RT-12: after a return the excess is money to give back.
                        ? __(PaymentSummary::of($record)->returned > 0 ? 'returns.money.due_to_buyer' : 'payments.overpaid', ['amount' => Money::format(PaymentSummary::of($record)->overpaid())])
                        : __('payments.remaining', ['amount' => Money::format(PaymentSummary::of($record)->remaining())]))
                    ->visible(fn (Order $record): bool => PaymentSummary::of($record)->overpaid() > 0 || PaymentSummary::of($record)->remaining() > 0),
                RepeatableEntry::make('payments')
                    ->hiddenLabel()
                    ->columnSpanFull()
                    ->visible(fn (Order $record): bool => $record->payments->isNotEmpty())
                    ->table([
                        TableColumn::make(__('payments.fields.paid_at')),
                        TableColumn::make(__('payments.fields.operation')),
                        TableColumn::make(__('payments.fields.amount'))->alignEnd(),
                        TableColumn::make(__('payments.fields.method')),
                        TableColumn::make(__('payments.fields.author')),
                        TableColumn::make(__('payments.fields.comment')),
                        TableColumn::make(__('payments.fields.state')),
                    ])
                    ->schema([
                        TextEntry::make('paid_at')->dateTime('d.m.Y H:i'),
                        TextEntry::make('kind')->formatStateUsing(fn (PaymentKind $state): string => $state->label()),
                        TextEntry::make('amount')->formatStateUsing(fn (string $state): string => Money::format(Money::fromRubles($state))),
                        TextEntry::make('method')->placeholder('—'),
                        TextEntry::make('author')->state(fn (OrderPayment $record): string => ($record->user->name ?? __('admin_orders.view.actor_system')).' ('.$record->source->label().')'),
                        TextEntry::make('comment')->placeholder('—'),
                        TextEntry::make('voided')->state(fn (OrderPayment $record): string => $record->voided_at === null ? '—' : __('payments.voided')),
                    ]),
            ]);
    }

    /**
     * RT-21: the returns of the request, with `returns.view`; one query, none while returns are off.
     */
    private static function returnsSection(): Section
    {
        return Section::make(__('returns.title'))
            ->visible(fn (Order $record): bool => app(WarehouseSettings::class)->returns_enabled
                && $record->type !== OrderType::Inquiry
                && $record->status === OrderStatus::Completed
                && Gate::allows('viewAny', OrderReturn::class))
            ->schema([
                RepeatableEntry::make('returns')
                    ->hiddenLabel()
                    ->state(function (Order $record): Collection {
                        // Loaded once and kept on the record: the entries ask for the state again for every column.
                        if (! $record->relationLoaded('returns')) {
                            $record->load('returns');
                            $payments = $record->payments->keyBy('id');

                            foreach ($record->returns as $return) {
                                $return->setRelation('refundPayment', $payments->get((int) $return->refund_payment_id));
                            }
                        }

                        return $record->returns;
                    })
                    ->placeholder(__('returns.order_block.empty'))
                    ->table([
                        TableColumn::make(__('returns.fields.number')),
                        TableColumn::make(__('returns.fields.status')),
                        TableColumn::make(__('returns.fields.refund_amount'))->alignEnd(),
                        TableColumn::make(__('returns.fields.money')),
                    ])
                    ->schema([
                        TextEntry::make('number')->url(fn (OrderReturn $record): string => OrderReturnResource::getUrl('view', ['record' => $record])),
                        TextEntry::make('status')->state(fn (OrderReturn $record): string => $record->status->label()),
                        TextEntry::make('refund_amount')->state(fn (OrderReturn $record): string => ReturnPresenter::money($record->refund_amount)),
                        TextEntry::make('money')->state(fn (OrderReturn $record): string => match (true) {
                            $record->status !== StockDocumentStatus::Posted => '—',
                            app(OrderDeskSettings::class)->payments_enabled => ReturnPresenter::refundState($record),
                            default => __('returns.money.to_return', ['amount' => Money::format(PaymentLedger::moneyPart($record))]),
                        }),
                    ]),
            ]);
    }

    /**
     * Whether the order carries anything for the «Промокод и ссылка» block.
     */
    private static function hasPromoData(Order $order): bool
    {
        return $order->promo_code !== null
            || $order->promo_link_id !== null
            || bccomp((string) $order->auto_discount, '0', 2) > 0
            || bccomp((string) $order->promo_discount, '0', 2) > 0
            || bccomp((string) $order->manual_discount, '0', 2) > 0
            || bccomp((string) $order->points_discount, '0', 2) > 0;
    }

    private static function digits(Order $order): string
    {
        return preg_replace('/\D+/', '', $order->customer_phone) ?? '';
    }

    /**
     * DL-12, WD-09: the region, city, tariff and weight of an order; nothing while both features are off.
     *
     * @return list<TextEntry>
     */
    private static function deliveryDataEntries(): array
    {
        $row = fn (Order $record): ?OrderDelivery => app(DeliveryFeatures::class)->addressPriced() ? $record->delivery : null;
        $entry = fn (string $name, Closure $value): TextEntry => TextEntry::make($name)
            ->label(__('delivery.order.'.Str::after($name, 'delivery_data_')))
            ->state($value)
            ->visible(fn (Order $record): bool => $row($record) !== null);
        $parcel = null;
        $weight = function (Order $record) use (&$parcel): array {
            return $parcel[$record->id] ??= app(OrderWeight::class)->of($record);
        };

        return [
            $entry('delivery_data_zone', fn (Order $record): string => $row($record)->zone_name ?? '—')->visible(fn (Order $record): bool => $row($record)?->kind === DeliveryKind::Zones),
            $entry('delivery_data_carrier', fn (Order $record): string => (string) $row($record)?->carrier?->label())->visible(fn (Order $record): bool => self::namesCarrier($row($record))),
            $entry('delivery_data_service', fn (Order $record): string => (string) $row($record)?->service?->label())->visible(fn (Order $record): bool => $row($record)?->service !== null),
            $entry('delivery_data_tariff', fn (Order $record): string => (string) $row($record)?->tariff_name)->visible(fn (Order $record): bool => $row($record)?->tariff_name !== null),
            $entry('delivery_data_point', fn (Order $record): string => implode(', ', array_filter([$row($record)?->pickup_point['name'] ?? null, $row($record)?->pickup_point['city'] ?? null, $row($record)?->pickup_point['address'] ?? null, $row($record)?->pickup_point['work_time'] ?? null])))
                ->visible(fn (Order $record): bool => $row($record)?->pickup_point !== null),
            TextEntry::make('delivery_data_gone')
                ->hiddenLabel()
                ->badge()
                ->color('danger')
                ->state(__('delivery.pickup.gone'))
                ->visible(fn (Order $record): bool => $row($record)?->pickup_point_gone_at !== null),
            $entry('delivery_data_region', fn (Order $record): string => Regions::name($row($record)?->region_code) ?? '—'),
            $entry('delivery_data_city', fn (Order $record): string => implode(', ', array_filter([$row($record)?->city, $row($record)?->postal_code]))),
            $entry('delivery_data_source', fn (Order $record): string => (string) $row($record)?->price_source->label()),
            $entry('delivery_data_term', fn (Order $record): string => DeliveryTerm::format($row($record)?->days_min, $row($record)?->days_max) ?? '—'),
            $entry('delivery_data_calculated', fn (Order $record): string => self::money($row($record)?->calculated_price, '—')),
            $entry('delivery_data_carrier_price', fn (Order $record): string => self::money($row($record)?->carrier_price, '—'))->visible(fn (Order $record): bool => $row($record)?->carrier !== null),
            TextEntry::make('delivery_data_unconfirmed')
                ->hiddenLabel()
                ->badge()
                ->color('warning')
                ->state(__('delivery.order.unconfirmed'))
                ->visible(fn (Order $record): bool => $row($record)?->price_confirmed === false),
            TextEntry::make('delivery_data_weight')
                ->label(__('delivery.order.weight'))
                ->state(function (Order $record) use ($weight): string {
                    ['parcel' => $estimate, 'current' => $current] = $weight($record);
                    $notes = array_filter([$estimate->estimated ? __('delivery.order.estimated') : null, $current ? __('delivery.order.current') : null]);

                    return Measure::formatWeight($estimate->weightG).($notes === [] ? '' : ' ('.implode(', ', $notes).')');
                })
                ->visible(fn (Order $record): bool => $record->type !== OrderType::Inquiry && app(DeliveryFeatures::class)->dimensions()),
            TextEntry::make('delivery_data_dimensions')
                ->label(__('delivery.order.dimensions'))
                ->state(function (Order $record) use ($weight): string {
                    $estimate = $weight($record)['parcel'];

                    return Measure::formatDimensions($estimate->lengthMm, $estimate->widthMm, $estimate->heightMm);
                })
                ->visible(fn (Order $record): bool => $record->type !== OrderType::Inquiry && app(DeliveryFeatures::class)->dimensions()),
        ];
    }

    private static function money(?string $value, string $empty): string
    {
        return $value === null ? $empty : Money::format(Money::fromRubles($value));
    }

    private static function change(OrderStatusHistory $history): string
    {
        $type = $history->order->type;
        $to = $history->to_status->label($type);

        return $history->from_status === null
            ? $to.' ('.__('admin_orders.view.created').')'
            : $history->from_status->label($type).' → '.$to;
    }

    /**
     * Where the unit price of a line came from (GP-12): «Ступень от 10 шт», «Точная цена группы», «Скидка группы», with
     * the retail price when it differs; null for lines without a source (orders placed before group prices).
     */
    public static function priceSourceLine(OrderItem $item): ?string
    {
        if ($item->price_source === null) {
            return null;
        }

        $label = $item->priceSourceName();

        $retail = $item->retail_price !== null ? Money::fromRubles($item->retail_price) : null;
        $price = $item->price !== null ? Money::fromRubles($item->price) : null;

        if ($item->price_source !== PriceSource::Retail && $retail !== null && $retail !== $price) {
            $label .= ', '.__('admin_group_prices.order.retail', ['price' => Money::format($retail)]);
        }

        return $label;
    }

    /**
     * BN-37: under a bundle line its components with their share of the total and what was taken from stock and
     * returned. Escaped here: the column is HTML.
     */
    public static function bundleLines(OrderItem $item): string
    {
        if (! $item->is_bundle) {
            return '';
        }

        $item->loadMissing('components');

        return implode('', $item->components->map(fn (OrderItemComponent $part): string => '<br><span class="text-sm text-gray-500">'.e(__('bundles.admin.order_part', [
            'name' => $part->displayName(),
            'sku' => $part->sku,
            'qty' => $part->qty,
            'amount' => Money::format(Money::fromRubles($part->amount)),
            'applied' => $part->stock_applied_qty,
            'returned' => $part->returned_qty,
        ])).'</span>')->all());
    }

    /**
     * Variant label and barcode of an order line (VR-12), null for a line without them.
     */
    public static function variantLine(OrderItem $item): ?string
    {
        $parts = array_filter([
            $item->variant_label,
            $item->barcode !== null && $item->barcode !== '' ? __('admin_variants.order.barcode', ['barcode' => $item->barcode]) : null,
        ]);

        return $parts === [] ? null : implode(' · ', $parts);
    }

    /**
     * DO-07: the consent of a manual order says how it was given and who noted it; a storefront request keeps the IP.
     */
    private static function consent(Order $record): string
    {
        $time = $record->consent_at->format('d.m.Y H:i');

        if ($record->consent_source === ConsentSource::Form) {
            return __('admin_orders.view.consent_value', ['time' => $time, 'ip' => $record->consent_ip]);
        }

        return __('order_desk.manual.view.consent.'.$record->consent_source->value, [
            'name' => $record->createdBy->name ?? __('order_desk.manual.view.staff_unknown'),
            'time' => $time,
        ]);
    }
}
