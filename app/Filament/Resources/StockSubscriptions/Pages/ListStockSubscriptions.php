<?php

declare(strict_types=1);

namespace App\Filament\Resources\StockSubscriptions\Pages;

use App\Filament\Resources\StockSubscriptions\StockSubscriptionResource;
use Filament\Resources\Pages\ListRecords;

class ListStockSubscriptions extends ListRecords
{
    protected static string $resource = StockSubscriptionResource::class;
}
