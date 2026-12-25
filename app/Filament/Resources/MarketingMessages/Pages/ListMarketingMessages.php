<?php

declare(strict_types=1);

namespace App\Filament\Resources\MarketingMessages\Pages;

use App\Filament\Resources\MarketingMessages\MarketingMessageResource;
use Filament\Resources\Pages\ListRecords;

class ListMarketingMessages extends ListRecords
{
    protected static string $resource = MarketingMessageResource::class;
}
