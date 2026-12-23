<?php

declare(strict_types=1);

namespace App\Filament\Resources\Products\Pages;

use App\Enums\AdminTable;
use App\Filament\Concerns\HasSavedViews;
use App\Filament\Resources\Products\ProductResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListProducts extends ListRecords
{
    use HasSavedViews;

    protected static string $resource = ProductResource::class;

    public function savedViewsTable(): AdminTable
    {
        return AdminTable::Products;
    }

    protected function getHeaderActions(): array
    {
        return [
            ...$this->savedViewActions(),
            CreateAction::make(),
        ];
    }
}
