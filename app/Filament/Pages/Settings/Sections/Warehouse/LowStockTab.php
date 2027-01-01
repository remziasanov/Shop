<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Warehouse;

use App\Filament\Support\FeatureStatus;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Мало на складе» (LS-01, LS-04, LS-06).
 */
final class LowStockTab
{
    public const MAX_RECIPIENTS = 10;

    /** Whether the feature exists. */
    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        $hours = array_combine(range(0, 23), array_map(fn (int $hour): string => sprintf('%02d:00', $hour), range(0, 23)));
        $days = array_combine(range(1, 7), array_map(fn (int $day): string => __('warehouse.settings.weekdays.'.$day), range(1, 7)));

        return Tab::make('low_stock')
            ->label(__('warehouse.settings.tabs.low_stock'))
            ->hidden(! self::isLive())
            ->schema([
                FeatureStatus::make('low_stock'),
                Toggle::make('low_stock_enabled')
                    ->label(__('warehouse.settings.fields.low_stock_enabled'))
                    ->helperText(__('warehouse.settings.hints.low_stock_enabled')),
                Toggle::make('low_stock_storefront')
                    ->label(__('warehouse.settings.fields.low_stock_storefront'))
                    ->helperText(__('warehouse.settings.hints.low_stock_storefront')),
                Toggle::make('low_stock_digest_mail')
                    ->label(__('warehouse.settings.fields.low_stock_digest_mail')),
                Toggle::make('low_stock_digest_telegram')
                    ->label(__('warehouse.settings.fields.low_stock_digest_telegram'))
                    ->helperText(__('warehouse.settings.hints.low_stock_digest_telegram')),
                TagsInput::make('low_stock_recipients')
                    ->label(__('warehouse.settings.fields.low_stock_recipients'))
                    ->helperText(__('warehouse.settings.hints.low_stock_recipients'))
                    ->nestedRecursiveRules(['email'])
                    ->rule('max:'.self::MAX_RECIPIENTS),
                Select::make('low_stock_hour')
                    ->label(__('warehouse.settings.fields.low_stock_hour'))
                    ->helperText(__('warehouse.settings.hints.low_stock_hour'))
                    ->options($hours)
                    ->native(false)
                    ->selectablePlaceholder(false)
                    ->required(),
                CheckboxList::make('low_stock_weekdays')
                    ->label(__('warehouse.settings.fields.low_stock_weekdays'))
                    ->options($days)
                    ->columns(4)
                    ->required(),
                Toggle::make('low_stock_skip_empty')
                    ->label(__('warehouse.settings.fields.low_stock_skip_empty')),
            ]);
    }
}
