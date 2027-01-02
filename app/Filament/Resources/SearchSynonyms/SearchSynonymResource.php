<?php

declare(strict_types=1);

namespace App\Filament\Resources\SearchSynonyms;

use App\Enums\AuditAction;
use App\Filament\Pages\SearchCluster;
use App\Filament\Resources\SearchSynonyms\Pages\CreateSearchSynonym;
use App\Filament\Resources\SearchSynonyms\Pages\EditSearchSynonym;
use App\Filament\Resources\SearchSynonyms\Pages\ListSearchSynonyms;
use App\Filament\Support\EmptyState;
use App\Models\SearchSynonym;
use App\Services\Search\SearchSynonymService;
use Closure;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * SR-02: synonym groups of the storefront search. The rules live in {@see SearchSynonymService}.
 */
class SearchSynonymResource extends Resource
{
    protected static ?string $model = SearchSynonym::class;

    protected static ?string $cluster = SearchCluster::class;

    protected static ?int $navigationSort = 10;

    protected static ?string $slug = 'synonyms';

    protected static bool $isGloballySearchable = false;

    public static function getNavigationLabel(): string
    {
        return __('search_admin.synonyms.tab');
    }

    public static function getModelLabel(): string
    {
        return __('search_admin.synonyms.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('search_admin.synonyms.plural');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TagsInput::make('words')
                ->label(__('search_admin.synonyms.fields.words'))
                ->helperText(__('search_admin.synonyms.fields.words_hint'))
                ->placeholder(__('search_admin.synonyms.fields.words_placeholder'))
                ->splitKeys(['Tab', ','])
                ->required()
                ->rule(fn (?SearchSynonym $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                    $error = app(SearchSynonymService::class)->error(is_array($value) ? $value : [], $record);

                    if ($error !== null) {
                        $fail($error);
                    }
                })
                ->columnSpanFull(),
            Toggle::make('is_active')
                ->label(__('search_admin.synonyms.fields.is_active'))
                ->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return EmptyState::apply($table, 'search_synonyms', [CreateAction::make()])
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('words')
                    ->label(__('search_admin.synonyms.table.words'))
                    ->state(fn (SearchSynonym $record): string => implode(', ', $record->words))
                    ->wrap(),
                ToggleColumn::make('is_active')
                    ->label(__('search_admin.synonyms.table.is_active'))
                    ->disabled(fn (SearchSynonym $record): bool => ! Gate::allows('update', $record))
                    ->updateStateUsing(function (SearchSynonym $record, mixed $state): bool {
                        Gate::authorize('update', $record);
                        app(SearchSynonymService::class)->setActive($record, (bool) $state);

                        return (bool) $state;
                    }),
                TextColumn::make('updated_at')
                    ->label(__('search_admin.synonyms.table.updated_at'))
                    ->dateTime()
                    ->sortable(),
            ])
            ->recordActions([
                EditAction::make(),
                self::deleteAction(),
            ])
            ->toolbarActions([
                DeleteBulkAction::make()->modalDescription(__('help_actions.catalog.synonym_delete_many'))->after(fn (Collection $records) => $records->each(
                    fn (SearchSynonym $record) => app(SearchSynonymService::class)->record(AuditAction::SearchSynonymDeleted, $record),
                )),
            ]);
    }

    public static function deleteAction(): DeleteAction
    {
        return DeleteAction::make()->modalDescription(__('help_actions.catalog.synonym_delete'))->after(
            fn (SearchSynonym $record) => app(SearchSynonymService::class)->record(AuditAction::SearchSynonymDeleted, $record),
        );
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSearchSynonyms::route('/'),
            'create' => CreateSearchSynonym::route('/create'),
            'edit' => EditSearchSynonym::route('/{record}/edit'),
        ];
    }
}
