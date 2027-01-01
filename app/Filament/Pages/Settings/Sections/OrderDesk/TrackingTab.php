<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\OrderDesk;

use App\Filament\Support\FeatureStatus;
use App\Services\Orders\ShippingCarriers;
use App\Services\Orders\TrackingLink;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;

/**
 * «Трек-номер» (TR-01, TR-02, TR-03, TR-05, TR-06): the switches and the list of delivery services. A stored code is
 * read-only; a service used by orders cannot be removed (checked on save by the page).
 */
final class TrackingTab
{
    /** Whether the feature exists: until then the tab is hidden. */
    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        return Tab::make('tracking')
            ->label(__('order_desk.tabs.tracking'))
            ->hidden(! self::isLive())
            ->schema([
                FeatureStatus::make('tracking_numbers'),
                Toggle::make('tracking_enabled')->label(__('order_desk.fields.tracking_enabled'))->helperText(__('order_desk.hints.tracking_enabled')),
                Toggle::make('tracking_required')->label(__('order_desk.fields.tracking_required')),
                Toggle::make('tracking_notify_shipped')->label(__('order_desk.fields.tracking_notify_shipped')),
                Repeater::make('shipping_carriers')
                    ->label(__('order_desk.fields.shipping_carriers'))
                    ->addActionLabel(__('order_desk.fields.shipping_carrier_add'))
                    ->maxItems(20)
                    ->reorderable()
                    ->schema([
                        // Set when the form is filled: the code of a saved service does not change.
                        Hidden::make('stored')->dehydrated(false),
                        TextInput::make('code')
                            ->label(__('order_desk.fields.carrier_code'))
                            ->helperText(__('order_desk.hints.carrier_code'))
                            ->required()
                            ->distinct()
                            ->maxLength(32)
                            ->regex('/^[a-z0-9_-]+$/')
                            ->disabled(fn (Get $get): bool => (bool) $get('stored'))
                            ->dehydrated(),
                        TextInput::make('name')->label(__('order_desk.fields.carrier_name'))->required()->maxLength(60),
                        TextInput::make('url_template')
                            ->label(__('order_desk.fields.carrier_url_template'))
                            ->helperText(__('order_desk.hints.carrier_url_template'))
                            ->maxLength(300)
                            ->rules([fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                $error = filled($value) ? ShippingCarriers::templateError(trim((string) $value)) : null;

                                if ($error !== null) {
                                    $fail($error);
                                }
                            }])
                            ->suffixAction(self::checkAction()),
                        Toggle::make('active')->label(__('order_desk.fields.carrier_active'))->default(true),
                    ])
                    ->columns(2),
            ]);
    }

    /** TR-02: «Проверить» puts a sample number into the template and shows the link; nothing is requested. */
    private static function checkAction(): Action
    {
        return Action::make('check_template')
            ->label(__('order_desk.tracking.check'))
            ->icon(Heroicon::OutlinedLink)
            ->schema([TextInput::make('number')->label(__('order_desk.tracking.check_number'))->required()->maxLength(100)])
            ->action(function (array $data, Get $get): void {
                $template = trim((string) $get('url_template'));
                $number = ShippingCarriers::normalizeNumber((string) $data['number']);
                $error = ShippingCarriers::templateError($template)
                    ?? (preg_match(ShippingCarriers::NUMBER_PATTERN, $number) === 1 ? null : __('order_desk.tracking.errors.number_invalid'));

                if ($error !== null) {
                    Notification::make()->danger()->title($error)->send();

                    return;
                }

                Notification::make()->success()->persistent()
                    ->title(__('order_desk.tracking.check_result'))
                    ->body(e((string) app(TrackingLink::class)->fill($template, $number)))
                    ->send();
            });
    }
}
