<?php

declare(strict_types=1);

namespace App\Filament\Resources\Exchange\ExchangeRuns\Pages;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\Exchange\ExchangeRuns\ExchangeRunResource;
use Filament\Resources\Pages\ListRecords;

class ListExchangeRuns extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = ExchangeRunResource::class;

    public static function helpPageId(): string
    {
        return 'list_exchange_runs';
    }
}
