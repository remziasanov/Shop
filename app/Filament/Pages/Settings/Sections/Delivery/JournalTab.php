<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Delivery;

use App\Filament\Resources\DeliveryRequests\DeliveryRequestResource;
use App\Services\Delivery\CarrierStats;
use Filament\Actions\Action;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;

/**
 * «Журнал» (DL-14): the summary of the last day and a link to the list of requests.
 */
final class JournalTab
{
    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        return Tab::make('journal')
            ->label(__('delivery_settings.tabs.journal'))
            ->hidden(! self::isLive())
            ->schema([
                Text::make(fn (): string => app(CarrierStats::class)->summary()),
                Actions::make([
                    Action::make('openJournal')
                        ->label(__('delivery_settings.actions.journal'))
                        ->url(fn (): string => DeliveryRequestResource::getUrl())
                        ->visible(fn (): bool => DeliveryRequestResource::canViewAny()),
                ]),
            ]);
    }
}
