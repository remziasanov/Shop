<?php

declare(strict_types=1);

namespace App\Filament\Resources\StockReceipts\Pages;

use App\Filament\Resources\StockReceipts\Actions\ReceiptActions;
use App\Filament\Resources\StockReceipts\StockReceiptResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewStockReceipt extends ViewRecord
{
    protected static string $resource = StockReceiptResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
            ReceiptActions::post(),
            ReceiptActions::pdf(),
            ReceiptActions::movements(),
            ReceiptActions::copy(),
            ReceiptActions::cancel(),
            ReceiptActions::delete(),
        ];
    }
}
