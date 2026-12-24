<?php

declare(strict_types=1);

namespace App\Filament\Resources\Blog\BlogPosts\Pages;

use App\Enums\BlockPlace;
use App\Filament\Concerns\EditsBlocks;
use App\Filament\Resources\Blog\BlogPosts\BlogPostResource;
use Filament\Resources\Pages\ViewRecord;

/** A published article opens read-only without `blog.publish` (BL-03). */
class ViewBlogPost extends ViewRecord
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
        return [BlogPostResource::openAction()];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        return $this->fillBlocks($data);
    }
}
