<?php

declare(strict_types=1);

namespace App\Filament\Resources\PromoCodes\Pages;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\PromoCodeBatches\Support\PromoBatchActions;
use App\Filament\Resources\PromoCodes\PromoCodeResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListPromoCodes extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = PromoCodeResource::class;

    public static function helpPageId(): string
    {
        return 'list_promo_codes';
    }

    protected function getHeaderActions(): array
    {
        return [
            PromoBatchActions::generate(),
            CreateAction::make(),
        ];
    }
}
