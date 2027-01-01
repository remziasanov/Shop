<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Warehouse;

use App\Enums\ReturnDisposition;
use App\Enums\ReturnReason;
use App\Filament\Support\FeatureStatus;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Возвраты» (RT-01, NF-106): the switch, the late warning, the default action per reason, the promo code of a full
 * return, the buyer notice, the cabinet and the texts of the statement.
 */
final class ReturnsTab
{
    /** Whether the feature exists. */
    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        return Tab::make('returns')
            ->label(__('warehouse.settings.tabs.returns'))
            ->hidden(! self::isLive())
            ->schema([
                FeatureStatus::make('returns'),
                Toggle::make('returns_enabled')
                    ->label(__('warehouse.settings.fields.returns_enabled'))
                    ->helperText(__('warehouse.settings.hints.returns_enabled')),
                TextInput::make('returns_warn_days')
                    ->label(__('warehouse.settings.fields.returns_warn_days'))
                    ->helperText(__('warehouse.settings.hints.returns_warn_days'))
                    ->integer()->required()->minValue(0)->maxValue(3650),
                Fieldset::make(__('warehouse.settings.fields.returns_dispositions'))
                    ->columns(['default' => 1, 'md' => 2])
                    ->schema(array_map(fn (ReturnReason $reason): Select => Select::make('returns_dispositions.'.$reason->value)
                        ->label($reason->label())
                        ->helperText(__('warehouse.settings.hints.returns_disposition'))
                        ->options(ReturnDisposition::options())
                        ->required()
                        ->selectablePlaceholder(false)
                        ->native(false), ReturnReason::cases())),
                Toggle::make('returns_release_promo')
                    ->label(__('warehouse.settings.fields.returns_release_promo'))
                    ->helperText(__('warehouse.settings.hints.returns_release_promo')),
                Toggle::make('returns_notify_customer')
                    ->label(__('warehouse.settings.fields.returns_notify_customer'))
                    ->helperText(__('warehouse.settings.hints.returns_notify_customer')),
                Textarea::make('returns_money_text')
                    ->label(__('warehouse.settings.fields.returns_money_text'))
                    ->rows(3)->maxLength(500),
                Toggle::make('returns_show_in_cabinet')
                    ->label(__('warehouse.settings.fields.returns_show_in_cabinet')),
                Textarea::make('returns_statement_intro')
                    ->label(__('warehouse.settings.fields.returns_statement_intro'))
                    ->rows(3)->maxLength(1000),
                Textarea::make('returns_statement_footer')
                    ->label(__('warehouse.settings.fields.returns_statement_footer'))
                    ->helperText(__('warehouse.settings.hints.returns_statement'))
                    ->rows(3)->maxLength(1000),
            ]);
    }
}
