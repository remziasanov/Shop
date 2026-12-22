<?php

declare(strict_types=1);

namespace App\Filament\Resources\SearchSynonyms\Pages;

use App\Filament\Resources\SearchSynonyms\SearchSynonymResource;
use App\Models\SearchSynonym;
use App\Services\Search\SearchSynonymService;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditSearchSynonym extends EditRecord
{
    protected static string $resource = SearchSynonymResource::class;

    protected function getHeaderActions(): array
    {
        return [SearchSynonymResource::deleteAction()];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var SearchSynonym $record */
        return app(SearchSynonymService::class)->save($record, $data);
    }
}
