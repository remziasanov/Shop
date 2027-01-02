<?php

declare(strict_types=1);

namespace App\Filament\Resources\PromoLinks\Pages;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\PromoLinks\PromoLinkResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListPromoLinks extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = PromoLinkResource::class;

    public static function helpPageId(): string
    {
        return 'list_promo_links';
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
