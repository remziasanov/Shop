<?php

declare(strict_types=1);

namespace App\Filament\Resources\DiscountRules\Pages;

use App\Filament\Resources\DiscountRules\DiscountRuleResource;
use App\Filament\Resources\DiscountRules\Tables\DiscountRulesTable;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewDiscountRule extends ViewRecord
{
    protected static string $resource = DiscountRuleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
            DiscountRulesTable::duplicateAction(),
            DiscountRulesTable::toggleAction(),
            DiscountRulesTable::archiveAction(),
        ];
    }
}
