<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\OrderDesk;

use App\Enums\ReportSaleMode;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Отчёты» (RP-01, RP-02, RP-15).
 */
final class ReportsTab
{
    /** Whether the feature exists: until then the tab is hidden. Task B of stage 26 flips it. */
    public static function isLive(): bool
    {
        return false;
    }

    public static function make(): Tab
    {
        return Tab::make('reports')
            ->label(__('order_desk.tabs.reports'))
            ->hidden(! self::isLive())
            ->schema([
                Toggle::make('reports_enabled')->label(__('order_desk.fields.reports_enabled')),
                Select::make('report_sale_mode')
                    ->label(__('order_desk.fields.report_sale_mode'))
                    ->helperText(__('order_desk.hints.report_sale_mode'))
                    ->options(ReportSaleMode::options())
                    ->selectablePlaceholder(false)
                    ->required(),
                Toggle::make('reports_dashboard')->label(__('order_desk.fields.reports_dashboard')),
            ]);
    }
}
