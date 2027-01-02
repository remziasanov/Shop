<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pages\Pages;

use App\Enums\BlockPlace;
use App\Filament\Concerns\EditsBlocks;
use App\Filament\Resources\Pages\PageResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditPage extends EditRecord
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
    protected function mutateFormDataBeforeFill(array $data): array
    {
        return $this->fillBlocks($data);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        return $this->saveBlocks($data, $this->getRecord());
    }

    protected function afterSave(): void
    {
        $record = $this->getRecord();
        $this->cleanBlocks($record);

        // Processed images instead of the consumed uploads, so a second save is consistent.
        if ($record->getAttribute('blocks') !== null) {
            $this->fillForm();
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            PageResource::openOnSiteAction(),
            DeleteAction::make()->modalDescription(__('help_actions.content.page_delete')),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return $this->keepingBlockFiles(fn (): Model => parent::handleRecordUpdate($record, $data), $record);
    }
}
