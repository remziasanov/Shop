<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Delivery;

use App\Enums\CarrierCheckResult;
use App\Filament\Pages\Settings\ManageDeliverySettings;
use App\Filament\Support\FeatureStatus;
use App\Services\Delivery\Hints\AddressHints;
use App\Settings\DeliverySettings;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;

/**
 * «Подсказки адреса» (AH-01, AH-03). The key is written only: the field is always empty.
 */
final class HintsTab
{
    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        $checked = fn (): bool => (app(DeliverySettings::class)->hints_check['result'] ?? null) === CarrierCheckResult::Ok->value;

        return Tab::make('hints')
            ->label(__('delivery_settings.tabs.hints'))
            ->hidden(! self::isLive())
            ->schema([
                FeatureStatus::make('address_hints'),
                Toggle::make('address_hints_enabled')
                    ->label(__('delivery_settings.fields.address_hints_enabled'))
                    ->helperText(fn (Get $get): string => __('delivery_settings.hints.'.($checked() && $get('policy_updated') ? 'address_hints_enabled' : 'needs_key_check')))
                    ->disabled(fn (Get $get): bool => ! $checked() || ! $get('policy_updated')),
                TextInput::make('hints_key_input')
                    ->label(__('delivery_settings.fields.hints_key'))
                    ->helperText(__('delivery_settings.hints.hints_key'))
                    ->password()
                    ->autocomplete('new-password')
                    ->maxLength(200)
                    ->placeholder(fn (): ?string => filled(app(DeliverySettings::class)->hints_key) ? __('delivery_settings.key_saved') : null)
                    ->dehydrated(false),
                Text::make(function (): string {
                    $row = app(DeliverySettings::class)->hints_check;

                    return $row === null
                        ? __('delivery_settings.check_none')
                        : __('delivery_settings.check_result', ['result' => CarrierCheckResult::from($row['result'])->label(), 'date' => CarbonImmutable::parse($row['at'])->format('d.m.Y H:i')]);
                }),
                Actions::make([
                    Action::make('check_hints')
                        ->label(__('delivery_settings.actions_hints_check'))
                        ->visible(fn (ManageDeliverySettings $livewire): bool => $livewire->canEdit())
                        ->action(fn (ManageDeliverySettings $livewire) => $livewire->checkHints()),
                ]),
                TextInput::make('hints_daily_limit')
                    ->label(__('delivery_settings.fields.hints_daily_limit'))
                    ->helperText(__('delivery_settings.hints.hints_daily_limit'))
                    ->integer()->minValue(100)->maxValue(100_000)->required(),
                Text::make(function (): string {
                    $hints = app(AddressHints::class);
                    $used = $hints->usedToday();
                    $limit = $hints->dailyLimit();

                    return __('delivery_settings.hints_usage', ['used' => $used, 'limit' => $limit, 'left' => max(0, $limit - $used)]);
                }),
                Toggle::make('hints_in_checkout')->label(__('delivery_settings.fields.hints_in_checkout')),
                Toggle::make('hints_in_account')->label(__('delivery_settings.fields.hints_in_account')),
                Toggle::make('hints_in_admin')->label(__('delivery_settings.fields.hints_in_admin')),
            ]);
    }
}
