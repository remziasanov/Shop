<?php

declare(strict_types=1);

namespace App\Filament\Resources\PickupPoints\Pages;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\PickupPoints\PickupPointResource;
use Filament\Resources\Pages\ListRecords;

class ListPickupPoints extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = PickupPointResource::class;

    public static function helpPageId(): string
    {
        return 'list_pickup_points';
    }
}
