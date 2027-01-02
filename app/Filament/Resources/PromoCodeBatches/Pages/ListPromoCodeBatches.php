<?php

declare(strict_types=1);

namespace App\Filament\Resources\PromoCodeBatches\Pages;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\PromoCodeBatches\PromoCodeBatchResource;
use App\Filament\Resources\PromoCodeBatches\Support\PromoBatchActions;
use Filament\Resources\Pages\ListRecords;

class ListPromoCodeBatches extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = PromoCodeBatchResource::class;

    public static function helpPageId(): string
    {
        return 'list_promo_code_batches';
    }

    protected function getHeaderActions(): array
    {
        return [
            PromoBatchActions::generate(),
        ];
    }
}
