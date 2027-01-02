<?php

declare(strict_types=1);

namespace App\Filament\Resources\PriceLists\Pages;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\PriceLists\PriceListResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListPriceLists extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = PriceListResource::class;

    public static function helpPageId(): string
    {
        return 'list_price_lists';
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
