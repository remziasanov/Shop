<?php

declare(strict_types=1);

namespace App\Filament\Resources\Collections\Tables;

use App\Enums\CollectionMode;
use App\Filament\Resources\Collections\CollectionResource;
use App\Filament\Resources\Collections\Pages\ListCollections;
use App\Models\Collection;
use App\Services\Access\CatalogAccess;
use App\Services\Catalog\CatalogVersion;
use App\Services\Collections\CollectionCounts;
use App\Services\Collections\CollectionSaver;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * CL-24: the list of collections; the order is changed by dragging.
 */
final class CollectionsTable
{
    private const STATES = ['active', 'off', 'waiting', 'finished', 'empty'];

    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->reorderable('sort_order')
            // The reorder writes with a query, not through the observer.
            ->afterReordering(fn () => CatalogVersion::bump())
            ->columns([
                ImageColumn::make('image_path')->label(__('collections.admin.table.image'))->disk('public'),
                TextColumn::make('name')->label(__('collections.admin.table.name'))->searchable()->sortable(),
                TextColumn::make('mode')->label(__('collections.admin.table.mode'))->formatStateUsing(fn (CollectionMode $state): string => $state->label()),
                TextColumn::make('products_count')
                    ->label(__('collections.admin.table.count'))
                    ->state(fn (Collection $record, ListCollections $livewire): int => $livewire->guestCount($record)),
                TextColumn::make('state')
                    ->label(__('collections.admin.table.state'))
                    ->badge()
                    ->state(fn (Collection $record, ListCollections $livewire): string => __('collections.admin.states.'.self::state($record, $livewire)))
                    ->color(fn (Collection $record, ListCollections $livewire): string => match (self::state($record, $livewire)) {
                        'active' => 'success',
                        'empty', 'waiting' => 'warning',
                        default => 'gray',
                    }),
                IconColumn::make('in_index')->label(__('collections.admin.table.in_list'))->boolean(),
            ])
            ->filters([
                SelectFilter::make('mode')->label(__('collections.admin.filters.mode'))->options(CollectionMode::options()),
                SelectFilter::make('state')
                    ->label(__('collections.admin.filters.state'))
                    ->options(array_combine(self::STATES, array_map(fn (string $state): string => __('collections.admin.states.'.$state), self::STATES)))
                    ->query(fn (Builder $query, array $data): Builder => self::filterState($query, $data['value'] ?? null)),
            ])
            ->recordActions([
                CollectionResource::openOnSiteAction(),
                Action::make('duplicate')
                    ->label(__('collections.admin.duplicate'))
                    ->icon(Heroicon::OutlinedDocumentDuplicate)
                    ->requiresConfirmation()
                    ->visible(fn (): bool => Gate::allows('create', Collection::class))
                    ->action(function (Collection $record): void {
                        abort_unless(Gate::allows('create', Collection::class), 403);
                        app(CollectionSaver::class)->duplicate($record);
                        Notification::make()->success()->title(__('collections.admin.duplicated'))->send();
                    }),
                EditAction::make(),
                DeleteAction::make()->modalDescription(__('help_actions.content.collection_delete')),
            ])
            ->recordUrl(fn (Collection $record): string => CollectionResource::getUrl('edit', ['record' => $record]));
    }

    private static function state(Collection $record, ListCollections $livewire): string
    {
        return match (true) {
            ! $record->is_active => 'off',
            $record->starts_at !== null && $record->starts_at->isFuture() => 'waiting',
            $record->ends_at !== null && $record->ends_at->isPast() => 'finished',
            $livewire->guestCount($record) === 0 => 'empty',
            default => 'active',
        };
    }

    /**
     * @param  Builder<Collection>  $query
     * @return Builder<Collection>
     */
    private static function filterState(Builder $query, mixed $state): Builder
    {
        $now = now();
        $current = fn (Builder $query) => $query->where('is_active', true)
            ->where(fn (Builder $q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', $now));

        if ($state === 'off') {
            return $query->where('is_active', false);
        }

        if ($state === 'waiting') {
            return $query->where('is_active', true)->where('starts_at', '>', $now);
        }

        if ($state === 'finished') {
            return $query->where('is_active', true)->where('ends_at', '<', $now);
        }

        if ($state === 'active' || $state === 'empty') {
            $candidates = Collection::query()->where('is_active', true)->get(['id', 'mode', 'rules']);
            $counts = app(CollectionCounts::class)->for($candidates, app(CatalogAccess::class)->guest());
            $empty = array_keys(array_filter($counts, fn (int $count): bool => $count === 0));
            $current($query);

            return $state === 'empty' ? $query->whereIn('id', $empty) : $query->whereNotIn('id', $empty);
        }

        return $query;
    }
}
