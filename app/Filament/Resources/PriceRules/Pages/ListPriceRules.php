<?php

declare(strict_types=1);

namespace App\Filament\Resources\PriceRules\Pages;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\PriceRules\PriceRuleResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListPriceRules extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = PriceRuleResource::class;

    public static function helpPageId(): string
    {
        return 'list_price_rules';
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
