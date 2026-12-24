<?php

declare(strict_types=1);

namespace App\Filament\Resources\Categories\Pages;

use App\Enums\BlockPlace;
use App\Filament\Concerns\EditsBlocks;
use App\Filament\Resources\Categories\CategoryResource;
use App\Filament\Resources\Categories\Pages\Concerns\MapsTreeErrors;
use App\Filament\Resources\Categories\Pages\Concerns\SavesCategoryImage;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateCategory extends CreateRecord
{
    use EditsBlocks;
    use MapsTreeErrors;
    use SavesCategoryImage;

    protected static string $resource = CategoryResource::class;

    /**
     * @return array<string, BlockPlace>
     */
    protected function blockFields(): array
    {
        return ['blocks_top' => BlockPlace::CategoryTop, 'blocks_bottom' => BlockPlace::CategoryBottom];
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
        return $this->keepingBlockFiles(fn (): Model => $this->guardTree(fn (): Model => $this->saveWithImage($data, fn (array $clean): Model => parent::handleRecordCreation($clean))));
    }
}
