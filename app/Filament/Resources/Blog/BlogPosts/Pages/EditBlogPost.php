<?php

declare(strict_types=1);

namespace App\Filament\Resources\Blog\BlogPosts\Pages;

use App\Enums\BlockPlace;
use App\Filament\Concerns\EditsBlocks;
use App\Filament\Resources\Blog\BlogPosts\BlogPostResource;
use App\Models\BlogPost;
use App\Services\Blog\BlogPostSaver;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditBlogPost extends EditRecord
{
    use EditsBlocks;

    protected static string $resource = BlogPostResource::class;

    /** @return array<string, BlockPlace> */
    protected function blockFields(): array
    {
        return ['blocks' => BlockPlace::Article];
    }

    protected function getHeaderActions(): array
    {
        return [
            BlogPostResource::openAction(),
            BlogPostResource::publishAction()->after(fn () => $this->fillForm()),
            BlogPostResource::unpublishAction()->after(fn () => $this->fillForm()),
            BlogPostResource::copyAction(),
            BlogPostResource::deleteAction()->successRedirectUrl(BlogPostResource::getUrl('index')),
        ];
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

    /** @param  array<string, mixed>  $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var BlogPost $record */
        return $this->keepingBlockFiles(fn (): Model => app(BlogPostSaver::class)->save($record, $data, BlogPostResource::user()), $record);
    }

    protected function afterSave(): void
    {
        $this->cleanBlocks($this->getRecord());

        // Processed images instead of the consumed uploads, so a second save is consistent.
        $this->fillForm();
    }
}
