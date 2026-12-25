<?php

declare(strict_types=1);

namespace App\Filament\Resources\OrderReturns\Pages;

use App\Filament\Resources\OrderReturns\Actions\ReturnActions;
use App\Filament\Resources\OrderReturns\OrderReturnResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewOrderReturn extends ViewRecord
{
    protected static string $resource = OrderReturnResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
            ReturnActions::post(),
            ReturnActions::markRefunded(),
            ReturnActions::statement(),
            ReturnActions::movements(),
            ReturnActions::cancel(),
            ReturnActions::delete(),
        ];
    }
}
