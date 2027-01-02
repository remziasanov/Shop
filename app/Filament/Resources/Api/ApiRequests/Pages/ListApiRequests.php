<?php

declare(strict_types=1);

namespace App\Filament\Resources\Api\ApiRequests\Pages;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\Api\ApiRequests\ApiRequestResource;
use Filament\Resources\Pages\ListRecords;

class ListApiRequests extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = ApiRequestResource::class;

    public static function helpPageId(): string
    {
        return 'list_api_requests';
    }
}
