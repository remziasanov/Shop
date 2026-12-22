<?php

declare(strict_types=1);

namespace App\Filament\Resources\StockDemand\Pages;

use App\Filament\Resources\StockDemand\StockDemandResource;
use Filament\Resources\Pages\ListRecords;

class ListStockDemand extends ListRecords
{
    protected static string $resource = StockDemandResource::class;
}
