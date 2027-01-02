<?php

declare(strict_types=1);

namespace App\Filament\Resources\Shipments\Pages;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\Shipments\ShipmentResource;
use Filament\Resources\Pages\ListRecords;

class ListShipments extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = ShipmentResource::class;

    public static function helpPageId(): string
    {
        return 'list_shipments';
    }
}
