<?php

declare(strict_types=1);

namespace App\Filament\Resources\Exchange\ExchangeRuns\Pages;

use App\Filament\Resources\Exchange\ExchangeRuns\ExchangeRunResource;
use Filament\Resources\Pages\ListRecords;

class ListExchangeRuns extends ListRecords
{
    protected static string $resource = ExchangeRunResource::class;
}
