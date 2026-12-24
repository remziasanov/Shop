<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pages\Pages;

use App\Enums\BlockPlace;
use App\Filament\Concerns\EditsBlocks;
use App\Filament\Resources\Pages\PageResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreatePage extends CreateRecord
{
    use EditsBlocks;

    protected static string $resource = PageResource::class;

    /**
     * @return array<string, BlockPlace>
     */
    protected function blockFields(): array
    {
        return ['blocks' => BlockPlace::Page];
    }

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
        return $this->keepingBlockFiles(fn (): Model => parent::handleRecordCreation($data));
    }
}
