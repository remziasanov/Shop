<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryRequests\Pages;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\DeliveryRequests\DeliveryRequestResource;
use Filament\Resources\Pages\ListRecords;

class ListDeliveryRequests extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = DeliveryRequestResource::class;

    public static function helpPageId(): string
    {
        return 'list_delivery_requests';
    }
}
