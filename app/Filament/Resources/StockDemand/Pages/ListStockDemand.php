<?php

declare(strict_types=1);

namespace App\Filament\Resources\StockDemand\Pages;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\StockDemand\StockDemandResource;
use Filament\Resources\Pages\ListRecords;

class ListStockDemand extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = StockDemandResource::class;

    public static function helpPageId(): string
    {
        return 'list_stock_demand';
    }
}
