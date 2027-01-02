<?php

declare(strict_types=1);

namespace App\Filament\Resources\SearchSynonyms\Pages;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\SearchSynonyms\SearchSynonymResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListSearchSynonyms extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = SearchSynonymResource::class;

    public static function helpPageId(): string
    {
        return 'list_search_synonyms';
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
