<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings;

use App\Enums\CarrierCode;
use App\Enums\CarrierService;
use App\Enums\DeliveryKind;
use App\Enums\SalesMode;
use App\Enums\StockDisplay;
use App\Enums\ZoneMiss;
use App\Filament\Concerns\AdminOnlySettingsPage;
use App\Rules\RublesAmount;
use App\Services\Delivery\CarrierRule;
use App\Services\Delivery\Carriers\CarrierManager;
use App\Services\Delivery\DeliveryFeatures;
use App\Services\Sales\MethodCodes;
use App\Settings\PromoSettings;
use App\Settings\SalesSettings;
use App\Support\Money;
use BackedEnum;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\SettingsPage;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class ManageSalesSettings extends SettingsPage
{
    /** DL-07: money fields of a carrier row, rubles in the form and kopecks in the settings. */
    private const CARRIER_MONEY = ['fallback_price', 'surcharge', 'price_min', 'price_max'];

    private const CARRIER_KEYS = ['carrier', 'carrier_service', 'fallback_price', 'fallback_term', 'markup_percent', 'surcharge', 'price_min', 'price_max', 'round_to'];

    use AdminOnlySettingsPage;

    protected static string $settings = SalesSettings::class;

    protected static string $translationKey = 'sales';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingCart;

    protected static ?int $navigationSort = 30;

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('shop.settings.sales.sections.mode'))->schema([
                Select::make('default_mode')
                    ->label(__('shop.settings.sales.fields.default_mode'))
                    ->helperText(__('shop.settings.sales.hints.default_mode'))
                    ->options(SalesMode::options())
                    ->required()
                    ->native(false),
                Toggle::make('stock_tracking')
                    ->label(__('shop.settings.sales.fields.stock_tracking'))
                    ->helperText(__('shop.settings.sales.hints.stock_tracking')),
                Toggle::make('allow_backorder')
                    ->label(__('shop.settings.sales.fields.allow_backorder'))
                    ->helperText(__('shop.settings.sales.hints.allow_backorder')),
                Select::make('stock_display')
                    ->label(__('shop.settings.sales.fields.stock_display'))
                    ->helperText(__('shop.settings.sales.hints.stock_display'))
                    ->options(StockDisplay::options())
                    ->required()
                    ->native(false),
                TextInput::make('low_stock_threshold')
                    ->label(__('shop.settings.sales.fields.low_stock_threshold'))
                    ->helperText(__('shop.settings.sales.hints.low_stock_threshold'))
                    ->numeric()
                    ->integer()
                    ->minValue(1)
                    ->required(),
                TextInput::make('reservation_hours')
                    ->label(__('shop.settings.sales.fields.reservation_hours'))
                    ->helperText(__('shop.settings.sales.hints.reservation_hours'))
                    ->numeric()
                    ->integer()
                    ->minValue(1)
                    ->maxValue(8760)
                    ->required(),
                Toggle::make('reservation_via_cart')
                    ->label(__('shop.settings.sales.fields.reservation_via_cart'))
                    ->helperText(__('shop.settings.sales.fields.reservation_via_cart_help')),
                TextInput::make('reservation_max_items')
                    ->label(__('shop.settings.sales.fields.reservation_max_items'))
                    ->helperText(__('shop.settings.sales.hints.reservation_max_items'))
                    ->numeric()
                    ->integer()
                    ->minValue(1)
                    ->maxValue(200)
                    ->required(),
                TextInput::make('min_order_amount')
                    ->label(__('shop.settings.sales.fields.min_order_amount'))
                    ->helperText(__('shop.settings.sales.hints.min_order_amount'))
                    ->inputMode('decimal')
                    ->rule(new RublesAmount)
                    ->suffix('₽')
                    ->required(),
            ])->columns(2),
            Section::make(__('shop.settings.sales.sections.delivery'))->schema([
                Repeater::make('delivery_methods')
                    ->hiddenLabel()
                    ->schema([
                        // CG-09: immutable method code, generated on save when missing.
                        Hidden::make('code'),
                        TextInput::make('name')
                            ->label(__('shop.settings.sales.fields.method_name'))
                            ->required()
                            ->maxLength(255),
                        TextInput::make('description')
                            ->label(__('shop.settings.sales.fields.method_description'))
                            ->helperText(__('shop.settings.sales.hints.delivery_description'))
                            ->maxLength(1000),
                        // DZ-02: hidden while zones are off; the stored kind of the row is kept on save.
                        Select::make('kind')
                            ->label(__('delivery.admin.method_kind'))
                            ->helperText(__('shop.settings.sales.hints.kind'))
                            ->options(fn (Get $get): array => self::kindOptions($get))
                            ->default(DeliveryKind::Fixed->value)
                            ->formatStateUsing(fn (?string $state): string => $state ?? DeliveryKind::Fixed->value)
                            ->selectablePlaceholder(false)
                            ->required()
                            ->live()
                            ->visible(fn (): bool => app(DeliveryFeatures::class)->zones() || app(DeliveryFeatures::class)->carriers()),
                        TextInput::make('price')
                            ->label(__('shop.settings.sales.fields.delivery_price'))
                            ->inputMode('decimal')
                            ->rule(new RublesAmount)
                            ->suffix('₽')
                            ->required()
                            ->visible(fn (Get $get): bool => ! self::isZonesRow($get) && ! self::isCarrierRow($get)),
                        Select::make('zone_miss')
                            ->label(__('delivery.admin.zone_miss'))
                            ->helperText(__('shop.settings.sales.hints.zone_miss'))
                            ->options(ZoneMiss::options())
                            ->formatStateUsing(fn (?string $state): string => $state ?? ZoneMiss::Hide->value)
                            ->selectablePlaceholder(false)
                            ->visible(fn (Get $get): bool => self::isZonesRow($get)),
                        TextInput::make('free_from')
                            ->label(__('shop.settings.sales.fields.free_from'))
                            ->helperText(__('shop.settings.sales.hints.free_from'))
                            ->inputMode('decimal')
                            ->rule(new RublesAmount)
                            ->suffix('₽'),
                        ...self::carrierFields(),
                        Toggle::make('requires_address')
                            ->label(__('shop.settings.sales.fields.requires_address'))
                            ->helperText(__('shop.settings.sales.hints.requires_address'))
                            // DL-06: the kind of the service decides it for a carrier method.
                            ->visible(fn (Get $get): bool => ! self::isCarrierRow($get)),
                        Toggle::make('is_active')
                            ->label(__('shop.settings.sales.fields.is_active'))
                            ->helperText(__('shop.settings.sales.hints.delivery_active'))
                            ->default(true),
                    ])
                    ->columns(2)
                    ->addActionLabel(__('shop.settings.add'))
                    ->itemLabel(fn (array $state): ?string => $state['name'] ?? null)
                    ->collapsible(),
            ]),
            Section::make(__('shop.settings.sales.sections.payment'))->schema([
                Repeater::make('payment_methods')
                    ->hiddenLabel()
                    ->schema([
                        // CG-09: immutable method code, generated on save when missing.
                        Hidden::make('code'),
                        TextInput::make('name')
                            ->label(__('shop.settings.sales.fields.method_name'))
                            ->required()
                            ->maxLength(255),
                        TextInput::make('description')
                            ->label(__('shop.settings.sales.fields.method_description'))
                            ->helperText(__('shop.settings.sales.hints.payment_description'))
                            ->maxLength(1000),
                        Toggle::make('is_active')
                            ->label(__('shop.settings.sales.fields.is_active'))
                            ->helperText(__('shop.settings.sales.hints.payment_active'))
                            ->default(true),
                    ])
                    ->columns(2)
                    ->addActionLabel(__('shop.settings.add'))
                    ->itemLabel(fn (array $state): ?string => $state['name'] ?? null)
                    ->collapsible(),
            ]),
            Section::make(__('shop.settings.sales.sections.numbering'))->schema([
                TextInput::make('order_prefix')
                    ->label(__('shop.settings.sales.fields.order_prefix'))
                    ->helperText(__('shop.settings.sales.hints.order_prefix'))
                    ->required()
                    ->maxLength(5)
                    ->alphaNum(),
                TextInput::make('reservation_prefix')
                    ->label(__('shop.settings.sales.fields.reservation_prefix'))
                    ->helperText(__('shop.settings.sales.hints.reservation_prefix'))
                    ->required()
                    ->maxLength(5)
                    ->alphaNum(),
                TextInput::make('inquiry_prefix')
                    ->label(__('shop.settings.sales.fields.inquiry_prefix'))
                    ->helperText(__('shop.settings.sales.hints.inquiry_prefix'))
                    ->required()
                    ->maxLength(5)
                    ->alphaNum(),
            ])->columns(3),
            // PM-12: «Возвращать код при отмене»; stored in PromoSettings, see the form data hooks below.
            Section::make(__('promo_admin.settings.section'))->schema([
                Toggle::make('promo_release_on_cancel')
                    ->label(__('promo_admin.settings.release_on_cancel'))
                    ->helperText(__('promo_admin.settings.release_on_cancel_hint')),
            ]),
            Section::make(__('shop.settings.sales.sections.thanks'))->schema([
                Textarea::make('thanks_order_text')
                    ->label(__('shop.settings.sales.fields.thanks_order_text'))
                    ->helperText(__('shop.settings.sales.hints.thanks_order_text'))
                    ->rows(2)
                    ->maxLength(2000),
                Textarea::make('thanks_reservation_text')
                    ->label(__('shop.settings.sales.fields.thanks_reservation_text'))
                    ->helperText(__('shop.settings.sales.hints.thanks_reservation_text'))
                    ->rows(2)
                    ->maxLength(2000),
                Textarea::make('thanks_inquiry_text')
                    ->label(__('shop.settings.sales.fields.thanks_inquiry_text'))
                    ->helperText(__('shop.settings.sales.hints.thanks_inquiry_text'))
                    ->rows(2)
                    ->maxLength(2000),
                TextInput::make('thanks_link_days')
                    ->label(__('shop.settings.sales.fields.thanks_link_days'))
                    ->helperText(__('shop.settings.sales.fields.thanks_link_days_hint'))
                    ->numeric()
                    ->integer()
                    ->required()
                    ->minValue(0)
                    ->maxValue(3650),
            ]),
        ])->columns(1);
    }

    /**
     * Settings keep money in kopecks (D-009); the form works in rubles.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['default_mode'] = $this->enumValue($data['default_mode']);
        $data['stock_display'] = $this->enumValue($data['stock_display']);
        $data['min_order_amount'] = Money::toRubles((int) $data['min_order_amount']);
        $data['promo_release_on_cancel'] = app(PromoSettings::class)->release_on_cancel;

        $data['delivery_methods'] = array_map(function (array $method): array {
            $method['price'] = Money::toRubles((int) ($method['price'] ?? 0));
            $method['free_from'] = isset($method['free_from']) ? Money::toRubles((int) $method['free_from']) : null;

            foreach (self::CARRIER_MONEY as $key) {
                $method[$key] = isset($method[$key]) ? Money::toRubles((int) $method[$key]) : null;
            }

            return $method;
        }, $data['delivery_methods']);

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data['default_mode'] = SalesMode::from((string) $data['default_mode']);
        $data['stock_display'] = StockDisplay::from((string) $data['stock_display']);
        $data['low_stock_threshold'] = (int) $data['low_stock_threshold'];
        $data['reservation_hours'] = (int) $data['reservation_hours'];
        $data['reservation_via_cart'] = (bool) ($data['reservation_via_cart'] ?? false);
        $data['reservation_max_items'] = max(1, (int) $data['reservation_max_items']);
        $data['min_order_amount'] = Money::fromRubles($data['min_order_amount']);

        // Not a SalesSettings property: saved into PromoSettings (PM-12).
        $promo = app(PromoSettings::class);
        $promo->release_on_cancel = (bool) ($data['promo_release_on_cancel'] ?? false);
        $promo->save();
        unset($data['promo_release_on_cancel']);

        // DZ-02: a hidden field is not submitted; the stored kind (and price of a zones row) stays with its code.
        $stored = collect(app(SalesSettings::class)->delivery_methods)->keyBy('code');

        $data['delivery_methods'] = array_values(array_map(function (array $method) use ($stored): array {
            $before = (array) ($stored->get($method['code'] ?? '') ?? []);

            // Only what the form submitted is in rubles; what a hidden field keeps is already stored.
            foreach (self::CARRIER_MONEY as $key) {
                if (array_key_exists($key, $method)) {
                    $method[$key] = filled($method[$key]) ? Money::fromRubles($method[$key]) : null;
                }
            }

            $method += array_intersect_key($before, array_flip(['kind', 'zone_miss', ...self::CARRIER_KEYS]));
            $method['price'] = array_key_exists('price', $method) ? Money::fromRubles($method['price']) : (int) ($before['price'] ?? 0);
            $method['free_from'] = filled($method['free_from'] ?? null) ? Money::fromRubles($method['free_from']) : null;
            $method['description'] = filled($method['description'] ?? null) ? $method['description'] : null;
            $method['requires_address'] = (bool) ($method['requires_address'] ?? false);
            $method['is_active'] = (bool) ($method['is_active'] ?? false);

            return $method;
        }, $data['delivery_methods'] ?? []));
        $data['delivery_methods'] = MethodCodes::ensure($data['delivery_methods']);

        $data['payment_methods'] = array_values(array_map(function (array $method): array {
            $method['description'] = filled($method['description'] ?? null) ? $method['description'] : null;
            $method['is_active'] = (bool) ($method['is_active'] ?? false);

            return $method;
        }, $data['payment_methods'] ?? []));
        $data['payment_methods'] = MethodCodes::ensure($data['payment_methods']);

        return $data;
    }

    /** @return list<TextInput|Select> the carrier part of a method row (DL-06, DL-07) */
    private static function carrierFields(): array
    {
        $visible = fn (Get $get): bool => self::isCarrierRow($get);
        $money = fn (string $name): TextInput => TextInput::make($name)
            ->label(__('delivery.admin.'.$name))
            ->inputMode('decimal')
            ->rule(new RublesAmount)
            ->suffix('₽')
            ->visible($visible);

        return [
            Select::make('carrier')
                ->label(__('delivery.admin.carrier'))
                ->helperText(__('shop.settings.sales.hints.carrier'))
                ->options(function (Get $get): array {
                    $options = [];

                    foreach (app(CarrierManager::class)->enabledCodes() as $code) {
                        $options[$code->value] = $code->label();
                    }

                    // A row of a service that was switched off keeps its name.
                    $current = CarrierCode::tryFrom((string) $get('carrier'));

                    return $current === null ? $options : $options + [$current->value => $current->label()];
                })
                ->required()
                ->visible($visible),
            Select::make('carrier_service')
                ->label(__('delivery.admin.carrier_service'))
                ->helperText(__('shop.settings.sales.hints.carrier_service'))
                ->options(fn (): array => CarrierService::options())
                ->required()
                ->visible($visible),
            $money('fallback_price')->helperText(__('delivery.admin.fallback_price_hint')),
            TextInput::make('fallback_term')
                ->label(__('delivery.admin.fallback_term'))
                ->maxLength(60)
                ->visible($visible),
            TextInput::make('markup_percent')
                ->label(__('delivery.admin.markup_percent'))
                ->integer()
                ->minValue(CarrierRule::MIN_PERCENT)
                ->maxValue(CarrierRule::MAX_PERCENT)
                ->default(0)
                ->visible($visible),
            TextInput::make('surcharge')
                ->label(__('delivery.admin.surcharge'))
                ->inputMode('decimal')
                ->rule('regex:/^-?\d{1,7}([.,]\d{1,2})?$/')
                ->suffix('₽')
                ->visible($visible),
            $money('price_min'),
            $money('price_max'),
            Select::make('round_to')
                ->label(__('delivery.admin.round_to'))
                ->helperText(__('shop.settings.sales.hints.round_to'))
                ->options(fn (): array => array_combine(CarrierRule::ROUND_TO, CarrierRule::ROUND_TO))
                ->formatStateUsing(fn (mixed $state): int => (int) ($state ?? CarrierRule::DEFAULT_ROUND))
                ->selectablePlaceholder(false)
                ->visible($visible),
        ];
    }

    /** @return array<string, string> */
    private static function kindOptions(Get $get): array
    {
        $features = app(DeliveryFeatures::class);
        $current = DeliveryKind::tryFrom((string) $get('kind'));
        $kinds = [DeliveryKind::Fixed];

        if ($features->zones() || $current === DeliveryKind::Zones) {
            $kinds[] = DeliveryKind::Zones;
        }

        if ($features->carriers() || $current === DeliveryKind::Carrier) {
            $kinds[] = DeliveryKind::Carrier;
        }

        return array_combine(array_map(fn (DeliveryKind $k): string => $k->value, $kinds), array_map(fn (DeliveryKind $k): string => $k->label(), $kinds));
    }

    private static function isCarrierRow(Get $get): bool
    {
        return $get('kind') === DeliveryKind::Carrier->value && app(DeliveryFeatures::class)->carriers();
    }

    private static function isZonesRow(Get $get): bool
    {
        return $get('kind') === DeliveryKind::Zones->value && app(DeliveryFeatures::class)->zones();
    }

    private function enumValue(mixed $value): string
    {
        return $value instanceof BackedEnum ? (string) $value->value : (string) $value;
    }
}
