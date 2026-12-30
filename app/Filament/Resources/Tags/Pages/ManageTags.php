<?php

declare(strict_types=1);

namespace App\Filament\Resources\Tags\Pages;

use App\Filament\Resources\Tags\TagResource;
use App\Models\Tag;
use App\Services\Tags\Tags;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageTags extends ManageRecords
{
    protected static string $resource = TagResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->modalHeading(__('automation.tags.create_title'))
                ->createAnother(false)
                ->using(fn (array $data): Tag => app(Tags::class)->create(TagResource::actor(), $data)),
        ];
    }
}
