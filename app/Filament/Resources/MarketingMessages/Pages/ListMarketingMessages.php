<?php

declare(strict_types=1);

namespace App\Filament\Resources\MarketingMessages\Pages;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\MarketingMessages\MarketingMessageResource;
use Filament\Resources\Pages\ListRecords;

class ListMarketingMessages extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = MarketingMessageResource::class;

    public static function helpPageId(): string
    {
        return 'list_marketing_messages';
    }
}
