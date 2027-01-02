<?php

declare(strict_types=1);

namespace App\Filament\Resources\Collections;

use App\Filament\Resources\Collections\Pages\CreateCollection;
use App\Filament\Resources\Collections\Pages\EditCollection;
use App\Filament\Resources\Collections\Pages\ListCollections;
use App\Filament\Resources\Collections\Schemas\CollectionForm;
use App\Filament\Resources\Collections\Tables\CollectionsTable;
use App\Filament\Support\EmptyState;
use App\Models\Collection;
use App\Settings\ContentSettings;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/**
 * CL-24: collections, group «Каталог». Nothing of it exists while collections are off (CL-01).
 */
class CollectionResource extends Resource
{
    protected static ?string $model = Collection::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static ?int $navigationSort = 40;

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?string $slug = 'collections';

    protected static bool $isGloballySearchable = false;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('shop.navigation.catalog');
    }

    public static function getModelLabel(): string
    {
        return __('collections.admin.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('collections.admin.plural');
    }

    public static function canAccess(): bool
    {
        return app(ContentSettings::class)->collections_enabled && parent::canAccess();
    }

    public static function form(Schema $schema): Schema
    {
        return CollectionForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return EmptyState::apply(CollectionsTable::configure($table), 'collections', [CreateAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCollections::route('/'),
            'create' => CreateCollection::route('/create'),
            'edit' => EditCollection::route('/{record}/edit'),
        ];
    }

    public static function openOnSiteAction(): Action
    {
        return Action::make('open_on_site')
            ->label(__('collections.admin.open_on_site'))
            ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
            ->color('gray')
            ->visible(fn (Collection $record): bool => $record->is_active)
            ->url(fn (Collection $record): string => route('collections.show', $record->slug))
            ->openUrlInNewTab();
    }
}
