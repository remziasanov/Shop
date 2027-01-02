<?php

declare(strict_types=1);

namespace App\Filament\Resources\Companies\Pages;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\Companies\CompanyResource;
use Filament\Resources\Pages\ListRecords;

class ListCompanies extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = CompanyResource::class;

    public static function helpPageId(): string
    {
        return 'list_companies';
    }
}
