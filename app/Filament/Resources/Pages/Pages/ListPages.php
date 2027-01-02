<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pages\Pages;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\Pages\PageResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListPages extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = PageResource::class;

    public static function helpPageId(): string
    {
        return 'list_pages';
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
