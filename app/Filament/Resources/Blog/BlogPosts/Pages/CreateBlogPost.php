<?php

declare(strict_types=1);

namespace App\Filament\Resources\Blog\BlogPosts\Pages;

use App\Enums\BlockPlace;
use App\Filament\Concerns\EditsBlocks;
use App\Filament\Resources\Blog\BlogPosts\BlogPostResource;
use App\Services\Blog\BlogPostSaver;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateBlogPost extends CreateRecord
{
    use EditsBlocks;

    protected static string $resource = BlogPostResource::class;

    /** @return array<string, BlockPlace> */
    protected function blockFields(): array
    {
        return ['blocks' => BlockPlace::Article];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return $this->saveBlocks($data);
    }

    /** @param  array<string, mixed>  $data */
    protected function handleRecordCreation(array $data): Model
    {
        return $this->keepingBlockFiles(fn (): Model => app(BlogPostSaver::class)->save(null, $data, BlogPostResource::user()));
    }

    protected function afterCreate(): void
    {
        $this->cleanBlocks($this->getRecord());
    }
}
