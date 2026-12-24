<?php

declare(strict_types=1);

namespace App\Filament\Resources\Categories\Pages;

use App\Enums\BlockPlace;
use App\Exceptions\AttributeException;
use App\Exceptions\OptionException;
use App\Filament\Concerns\EditsBlocks;
use App\Filament\Resources\Categories\CategoryResource;
use App\Filament\Resources\Categories\Pages\Concerns\MapsTreeErrors;
use App\Filament\Resources\Categories\Pages\Concerns\SavesCategoryImage;
use App\Models\Category;
use App\Services\Variants\CategoryFilterRows;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;

class EditCategory extends EditRecord
{
    use EditsBlocks;
    use MapsTreeErrors;
    use SavesCategoryImage;

    protected static string $resource = CategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CategoryResource::openOnSiteAction(),
            CategoryResource::deleteAction(),
        ];
    }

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
    protected function mutateFormDataBeforeSave(array $data): array
    {
        return $this->saveBlocks($data, $this->getRecord());
    }

    protected function afterSave(): void
    {
        $record = $this->getRecord();
        $this->cleanBlocks($record);

        // Processed images instead of the consumed uploads, so a second save is consistent.
        if ($record->getAttribute('blocks_top') !== null || $record->getAttribute('blocks_bottom') !== null) {
            $this->fillForm();
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $own = (bool) ($data['filters_own'] ?? false);
        $rows = array_values((array) ($data['filters'] ?? []));
        unset($data['filters_own'], $data['filters']);

        return $this->keepingBlockFiles(fn (): Model => $this->guardTree(fn (): Model => $this->saveWithImage($data, function (array $clean) use ($record, $own, $rows): Model {
            $saved = parent::handleRecordUpdate($record, $clean);

            if ($saved instanceof Category) {
                try {
                    app(CategoryFilterRows::class)->save($saved, $own, $rows);
                } catch (AttributeException|OptionException $e) {
                    // Halts inside the transaction of saveWithImage(): the category is not saved either.
                    Notification::make()->danger()->title($e->getMessage())->send();

                    throw new Halt;
                }
            }

            return $saved;
        })), $record);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $record = $this->getRecord();

        if ($record instanceof Category) {
            $state = app(CategoryFilterRows::class)->state($record);
            $data['filters_own'] = $state['own'];
            $data['filters'] = $state['rows'];
        }

        return $this->fillBlocks($data);
    }
}
