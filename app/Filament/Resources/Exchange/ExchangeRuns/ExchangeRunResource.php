<?php

declare(strict_types=1);

namespace App\Filament\Resources\Exchange\ExchangeRuns;

use App\Enums\ExchangeDirection;
use App\Enums\ExchangeRunState;
use App\Filament\Resources\Exchange\ExchangeRuns\Pages\ListExchangeRuns;
use App\Filament\Resources\Imports\ImportResource;
use App\Filament\Support\EmptyState;
use App\Models\ExchangeRun;
use App\Services\Export\ExportManager;
use App\Services\Integrations\Exchange\ExchangeFeatures;
use App\Services\Users\PermissionService;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * IX-10: the journal of exchange runs (both directions), with a link to the report of the import.
 */
class ExchangeRunResource extends Resource
{
    protected static ?string $model = ExchangeRun::class;

    /** Russian labels are sentence case: «Журнал правил», not «Журнал Правил». */
    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $slug = 'exchange-journal';

    // Reached from the «Обмен» section, not from the menu.
    protected static bool $shouldRegisterNavigation = false;

    protected static bool $isGloballySearchable = false;

    public static function canViewAny(): bool
    {
        return app(ExchangeFeatures::class)->seen() && app(PermissionService::class)->allowsCurrent('exchange.view');
    }

    public static function getModelLabel(): string
    {
        return __('integrations.exchange.journal.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('integrations.exchange.journal.title');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['source:id,name', 'export']);
    }

    public static function table(Table $table): Table
    {
        return EmptyState::apply($table, 'exchange_runs')
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('started_at')->label(__('integrations.exchange.journal.started'))->dateTime()->sortable(),
                TextColumn::make('source.name')->label(__('integrations.exchange.journal.source'))->placeholder(__('integrations.exchange.journal.orders')),
                TextColumn::make('direction')->label(__('integrations.exchange.journal.direction'))
                    ->formatStateUsing(fn (ExchangeDirection $state): string => __('integrations.exchange.directions.'.$state->value)),
                TextColumn::make('state')->label(__('integrations.exchange.journal.state'))->badge()
                    ->formatStateUsing(fn (ExchangeRunState $state): string => __('integrations.exchange.run_states.'.$state->value))
                    ->color(fn (ExchangeRunState $state): string => match ($state) {
                        ExchangeRunState::Done => 'success',
                        ExchangeRunState::Halted => 'warning',
                        ExchangeRunState::Failed => 'danger',
                        ExchangeRunState::Fetched => 'info',
                        ExchangeRunState::Unchanged => 'gray',
                    }),
                TextColumn::make('rows')->label(__('integrations.exchange.journal.rows'))->placeholder('—')->alignEnd(),
                TextColumn::make('bytes')->label(__('integrations.exchange.journal.size'))->placeholder('—')->alignEnd()
                    ->formatStateUsing(fn (int $state): string => __('integrations.exchange.journal.kb', ['size' => max(1, intdiv($state, 1024))])),
                TextColumn::make('message_key')->label(__('integrations.exchange.journal.message'))->placeholder('—')->wrap()
                    // A halt message carries numbers: the import shows them, the journal its short name.
                    ->formatStateUsing(fn (string $state): string => str_starts_with($state, 'integrations.exchange.halt.')
                        ? __('integrations.exchange.halt_short.'.substr($state, strlen('integrations.exchange.halt.')))
                        : __($state)),
            ])
            ->filters([
                SelectFilter::make('exchange_source_id')->label(__('integrations.exchange.journal.source'))->relationship('source', 'name'),
                SelectFilter::make('state')->label(__('integrations.exchange.journal.state'))->options(self::options('run_states', ExchangeRunState::cases())),
                SelectFilter::make('direction')->label(__('integrations.exchange.journal.direction'))->options(self::options('directions', ExchangeDirection::cases())),
            ])
            ->recordActions([
                Action::make('file')
                    ->label(__('integrations.exchange.journal.file'))
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->visible(fn (ExchangeRun $record): bool => $record->export !== null && app(ExportManager::class)->fileExists($record->export) && Gate::allows('download', $record->export))
                    ->url(fn (ExchangeRun $record): ?string => $record->export === null ? null : route('admin.exports.download', $record->export)),
                Action::make('import')
                    ->label(__('integrations.exchange.journal.report'))
                    ->icon(Heroicon::OutlinedEye)
                    ->visible(fn (ExchangeRun $record): bool => $record->import_id !== null && ImportResource::canViewAny())
                    ->url(fn (ExchangeRun $record): ?string => $record->import_id === null ? null : ImportResource::getUrl('view', ['record' => $record->import_id])),
            ])
            ->toolbarActions([]);
    }

    /**
     * @param  list<\BackedEnum>  $cases
     * @return array<string, string>
     */
    private static function options(string $group, array $cases): array
    {
        $options = [];

        foreach ($cases as $case) {
            $options[(string) $case->value] = __('integrations.exchange.'.$group.'.'.$case->value);
        }

        return $options;
    }

    public static function getPages(): array
    {
        return ['index' => ListExchangeRuns::route('/')];
    }
}
