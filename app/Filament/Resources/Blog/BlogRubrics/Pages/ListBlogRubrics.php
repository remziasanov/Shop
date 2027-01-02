<?php

declare(strict_types=1);

namespace App\Filament\Resources\Blog\BlogRubrics\Pages;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\Blog\BlogRubrics\BlogRubricResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListBlogRubrics extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = BlogRubricResource::class;

    public static function helpPageId(): string
    {
        return 'list_blog_rubrics';
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
