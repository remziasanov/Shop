<?php

declare(strict_types=1);

namespace App\Filament\Resources\Blog\BlogRubrics\Pages;

use App\Filament\Resources\Blog\BlogRubrics\BlogRubricResource;
use Filament\Resources\Pages\CreateRecord;

class CreateBlogRubric extends CreateRecord
{
    protected static string $resource = BlogRubricResource::class;
}
