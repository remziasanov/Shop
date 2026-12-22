<?php

declare(strict_types=1);

namespace App\Filament\Resources\SearchSynonyms\Pages;

use App\Filament\Resources\SearchSynonyms\SearchSynonymResource;
use App\Models\SearchSynonym;
use App\Services\Search\SearchSynonymService;
use Filament\Resources\Pages\CreateRecord;

class CreateSearchSynonym extends CreateRecord
{
    protected static string $resource = SearchSynonymResource::class;

    /**
     * SR-06: «Добавить синоним» of the report opens the form with the query as the first word.
     */
    protected function afterFill(): void
    {
        $word = request()->query('word');

        if (is_string($word) && $word !== '') {
            $this->data['words'] = [mb_substr($word, 0, SearchSynonymService::MAX_LENGTH)];
        }
    }

    protected function handleRecordCreation(array $data): SearchSynonym
    {
        return app(SearchSynonymService::class)->save(null, $data);
    }
}
