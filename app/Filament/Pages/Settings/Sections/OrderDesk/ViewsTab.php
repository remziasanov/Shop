<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\OrderDesk;

use App\Filament\Pages\Settings\ManageOrderDeskSettings;
use App\Filament\Support\FeatureStatus;
use App\Services\Admin\TableViewPresets;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Представления» (RP-18) with the list of ready-made views (RP-19). The form shows the views to offer; the setting keeps
 * the hidden ones ({@see ManageOrderDeskSettings} turns one into the other), so a new preset is shown by default.
 */
final class ViewsTab
{
    /** Whether the feature exists. */
    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        return Tab::make('views')
            ->label(__('order_desk.tabs.views'))
            ->hidden(! self::isLive())
            ->schema([
                FeatureStatus::make('saved_views'),
                Toggle::make('saved_views_enabled')
                    ->label(__('order_desk.fields.saved_views_enabled'))
                    ->helperText(__('order_desk.hints.saved_views_enabled')),
                CheckboxList::make('saved_views_hidden_presets')
                    ->label(__('order_desk.fields.saved_views_shown'))
                    ->helperText(__('order_desk.hints.saved_views_shown'))
                    ->options(fn (): array => app(TableViewPresets::class)->settingOptions())
                    ->columns(2),
            ]);
    }
}
