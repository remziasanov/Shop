<?php

declare(strict_types=1);

namespace App\Filament\Resources\Collections\Pages;

use App\Filament\Concerns\EditsBlocks;
use App\Filament\Resources\Collections\CollectionResource;
use App\Filament\Resources\Collections\Pages\Concerns\EditsCollection;
use App\Models\Collection;
use App\Services\Collections\CollectionSaver;
use App\Services\Collections\CollectionWarnings;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditCollection extends EditRecord
{
    use EditsBlocks;
    use EditsCollection;

    protected static string $resource = CollectionResource::class;

    /** @var list<string> CL-24: warnings of the stored collection; they never block saving. */
    public array $warnings = [];

    public function mount(int|string $record): void
    {
        parent::mount($record);
        $this->refreshWarnings();
    }

    protected function getHeaderActions(): array
    {
        return [
            CollectionResource::openOnSiteAction(),
            DeleteAction::make()->modalDescription(__('help_actions.content.collection_delete')),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var Collection $record */
        $record = $this->getRecord();

        return $this->fillBlocks($this->fillCollection($record, $data));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        return $this->saveBlocks($data, $this->getRecord());
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Collection $record */
        return $this->keepingBlockFiles(fn (): Model => app(CollectionSaver::class)->save($record, $data), $record);
    }

    protected function afterSave(): void
    {
        $this->cleanBlocks($this->getRecord());
        $this->rulesPreview = [];
        $this->refreshWarnings();
        // Processed images and normalized values instead of the consumed uploads.
        $this->fillForm();
    }

    private function refreshWarnings(): void
    {
        /** @var Collection $record */
        $record = $this->getRecord();
        $this->warnings = app(CollectionWarnings::class)->for($record);
    }
}
