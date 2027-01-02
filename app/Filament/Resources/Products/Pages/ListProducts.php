<?php

declare(strict_types=1);

namespace App\Filament\Resources\Products\Pages;

use App\Enums\AdminTable;
use App\Enums\ProductKind;
use App\Filament\Concerns\HasPageHelp;
use App\Filament\Concerns\HasSavedViews;
use App\Filament\Resources\Products\ProductResource;
use App\Models\Product;
use App\Services\Bundles\BundleFeatures;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Gate;

class ListProducts extends ListRecords
{
    use HasPageHelp;
    use HasSavedViews;

    protected static string $resource = ProductResource::class;

    public static function helpPageId(): string
    {
        return 'list_products';
    }

    public function savedViewsTable(): AdminTable
    {
        return AdminTable::Products;
    }

    protected function getHeaderActions(): array
    {
        return [
            ...$this->savedViewActions(),
            CreateAction::make(),
            // BN-47: the type is chosen here and never changes (BN-02).
            Action::make('createBundle')
                ->label(__('bundles.admin.create'))
                ->color('gray')
                ->visible(fn (): bool => app(BundleFeatures::class)->enabled() && Gate::allows('create', Product::class))
                ->url(fn (): string => ProductResource::getUrl('create', ['kind' => ProductKind::Bundle->value])),
        ];
    }
}
