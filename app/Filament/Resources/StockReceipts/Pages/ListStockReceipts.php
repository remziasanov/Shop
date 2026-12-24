<?php

declare(strict_types=1);

namespace App\Filament\Resources\StockReceipts\Pages;

use App\Filament\Resources\StockReceipts\StockReceiptResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListStockReceipts extends ListRecords
{
    protected static string $resource = StockReceiptResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label(__('receiving.actions.create'))];
    }
}
