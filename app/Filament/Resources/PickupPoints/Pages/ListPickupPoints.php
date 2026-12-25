<?php

declare(strict_types=1);

namespace App\Filament\Resources\PickupPoints\Pages;

use App\Filament\Resources\PickupPoints\PickupPointResource;
use Filament\Resources\Pages\ListRecords;

class ListPickupPoints extends ListRecords
{
    protected static string $resource = PickupPointResource::class;
}
