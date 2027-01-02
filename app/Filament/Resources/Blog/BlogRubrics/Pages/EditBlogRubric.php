<?php

declare(strict_types=1);

namespace App\Filament\Resources\Blog\BlogRubrics\Pages;

use App\Filament\Resources\Blog\BlogRubrics\BlogRubricResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditBlogRubric extends EditRecord
{
    protected static string $resource = BlogRubricResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()->modalDescription(__('help_actions.content.rubric_delete'))];
    }
}
