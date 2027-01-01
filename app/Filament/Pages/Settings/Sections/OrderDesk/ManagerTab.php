<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\OrderDesk;

use App\Filament\Support\FeatureStatus;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Менеджер» (RP-12): the switch of the responsible manager interface, independent of the other tabs.
 */
final class ManagerTab
{
    /** Whether the feature exists. */
    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        return Tab::make('manager')
            ->label(__('order_desk.tabs.manager'))
            ->hidden(! self::isLive())
            ->schema([
                FeatureStatus::make('manager_field'),
                Toggle::make('manager_field_enabled')
                    ->label(__('order_desk.fields.manager_field_enabled'))
                    ->helperText(__('order_desk.hints.manager_field_enabled')),
            ]);
    }
}
