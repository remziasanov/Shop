<?php

declare(strict_types=1);

namespace App\Filament\Resources\SearchMisses;

use App\Filament\Pages\SearchCluster;
use App\Filament\Resources\SearchMisses\Pages\ListSearchMisses;
use App\Filament\Resources\SearchSynonyms\SearchSynonymResource;
use App\Filament\Support\EmptyState;
use App\Models\SearchMiss;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * SR-06: what visitors searched for and did not find.
 */
class SearchMissResource extends Resource
{
    protected static ?string $model = SearchMiss::class;

    protected static ?string $cluster = SearchCluster::class;

    protected static ?int $navigationSort = 20;

    protected static ?string $slug = 'misses';

    protected static bool $isGloballySearchable = false;

    public static function getNavigationLabel(): string
    {
        return __('search_admin.misses.tab');
    }

    public static function getModelLabel(): string
    {
        return __('search_admin.misses.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('search_admin.misses.plural');
    }

    public static function table(Table $table): Table
    {
        return EmptyState::apply($table, 'search_misses')
            ->defaultSort('hits', 'desc')
            ->columns([
                TextColumn::make('query')
                    ->label(__('search_admin.misses.table.query'))
                    ->searchable()
                    ->wrap(),
                TextColumn::make('hits')
                    ->label(__('search_admin.misses.table.hits'))
                    ->sortable(),
                TextColumn::make('last_seen_at')
                    ->label(__('search_admin.misses.table.last_seen_at'))
                    ->dateTime()
                    ->sortable(),
            ])
            ->recordActions([
                Action::make('add_synonym')
                    ->label(__('search_admin.misses.actions.add_synonym'))
                    ->icon(Heroicon::OutlinedPlus)
                    ->visible(fn (): bool => SearchSynonymResource::canCreate())
                    ->url(fn (SearchMiss $record): string => SearchSynonymResource::getUrl('create', ['word' => $record->query])),
                DeleteAction::make()->modalDescription(__('help_actions.catalog.search_miss_delete')),
            ])
            ->toolbarActions([
                DeleteBulkAction::make()->modalDescription(__('help_actions.catalog.search_miss_delete_many')),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSearchMisses::route('/'),
        ];
    }
}
