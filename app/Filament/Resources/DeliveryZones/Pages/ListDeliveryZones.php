<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryZones\Pages;

use App\Filament\Resources\DeliveryZones\Actions\ZoneActions;
use App\Filament\Resources\DeliveryZones\DeliveryZoneResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListDeliveryZones extends ListRecords
{
    protected static string $resource = DeliveryZoneResource::class;

    protected function getHeaderActions(): array
    {
        return [ZoneActions::checkAddress(), ZoneActions::download(), ZoneActions::upload(), CreateAction::make()];
    }
}
