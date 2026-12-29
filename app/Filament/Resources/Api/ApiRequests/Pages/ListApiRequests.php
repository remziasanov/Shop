<?php

declare(strict_types=1);

namespace App\Filament\Resources\Api\ApiRequests\Pages;

use App\Filament\Resources\Api\ApiRequests\ApiRequestResource;
use Filament\Resources\Pages\ListRecords;

class ListApiRequests extends ListRecords
{
    protected static string $resource = ApiRequestResource::class;
}
