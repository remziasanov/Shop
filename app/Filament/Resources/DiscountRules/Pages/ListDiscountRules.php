<?php

declare(strict_types=1);

namespace App\Filament\Resources\DiscountRules\Pages;

use App\Filament\Resources\DiscountRules\Actions\PreviewAction;
use App\Filament\Resources\DiscountRules\DiscountRuleResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListDiscountRules extends ListRecords
{
    protected static string $resource = DiscountRuleResource::class;

    protected function getHeaderActions(): array
    {
        return [PreviewAction::make(), CreateAction::make()];
    }
}
