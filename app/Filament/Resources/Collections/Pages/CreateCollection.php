<?php

declare(strict_types=1);

namespace App\Filament\Resources\Collections\Pages;

use App\Filament\Concerns\EditsBlocks;
use App\Filament\Resources\Collections\CollectionResource;
use App\Filament\Resources\Collections\Pages\Concerns\EditsCollection;
use App\Services\Collections\CollectionSaver;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateCollection extends CreateRecord
{
    use EditsBlocks;
    use EditsCollection;

    protected static string $resource = CollectionResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return $this->saveBlocks($data);
    }

    protected function afterCreate(): void
    {
        $this->cleanBlocks($this->getRecord());
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        return $this->keepingBlockFiles(fn (): Model => app(CollectionSaver::class)->save(null, $data));
    }
}
