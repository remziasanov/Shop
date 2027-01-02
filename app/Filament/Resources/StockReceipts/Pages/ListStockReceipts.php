<?php

declare(strict_types=1);

namespace App\Filament\Resources\StockReceipts\Pages;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\StockReceipts\StockReceiptResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListStockReceipts extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = StockReceiptResource::class;

    public static function helpPageId(): string
    {
        return 'list_stock_receipts';
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label(__('receiving.actions.create'))];
    }
}
