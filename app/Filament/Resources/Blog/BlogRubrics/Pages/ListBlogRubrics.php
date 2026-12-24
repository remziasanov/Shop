<?php

declare(strict_types=1);

namespace App\Filament\Resources\Blog\BlogRubrics\Pages;

use App\Filament\Resources\Blog\BlogRubrics\BlogRubricResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListBlogRubrics extends ListRecords
{
    protected static string $resource = BlogRubricResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
