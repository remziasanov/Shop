<?php

declare(strict_types=1);

namespace App\Filament\Resources\PriceHistory\Pages;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\PriceHistory\PriceHistoryResource;
use Filament\Resources\Pages\ListRecords;

class ListPriceHistory extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = PriceHistoryResource::class;

    public static function helpPageId(): string
    {
        return 'list_price_history';
    }
}
