<?php

declare(strict_types=1);

namespace App\Filament\Resources\StockSubscriptions\Pages;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\StockSubscriptions\StockSubscriptionResource;
use Filament\Resources\Pages\ListRecords;

class ListStockSubscriptions extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = StockSubscriptionResource::class;

    public static function helpPageId(): string
    {
        return 'list_stock_subscriptions';
    }
}
