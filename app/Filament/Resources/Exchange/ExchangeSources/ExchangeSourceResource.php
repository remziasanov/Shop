<?php

declare(strict_types=1);

namespace App\Filament\Resources\Exchange\ExchangeSources;

use App\Enums\EmptyCellPolicy;
use App\Enums\ExchangeFormat;
use App\Enums\ExchangeMissingUnits;
use App\Enums\ExchangeSchedule;
use App\Enums\ExchangeSourceKind;
use App\Enums\ImportMode;
use App\Enums\ImportStatus;
use App\Filament\Resources\Exchange\ExchangeSources\Pages\CreateExchangeSource;
use App\Filament\Resources\Exchange\ExchangeSources\Pages\EditExchangeSource;
use App\Filament\Resources\Exchange\ExchangeSources\Pages\ListExchangeSources;
use App\Filament\Resources\Imports\ImportResource;
use App\Filament\Support\EmptyState;
use App\Jobs\FetchExchangeFile;
use App\Models\ExchangeSource;
use App\Models\Import;
use App\Models\User;
use App\Services\Integrations\Exchange\ExchangeFeatures;
use App\Services\Integrations\Exchange\ExchangePaths;
use App\Services\Integrations\Exchange\ExchangeSources;
use App\Services\Users\PermissionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * «Интеграции → Обмен» (IX-02, IX-10): the sources of the automatic import. Every change goes through
 * {@see ExchangeSources}; the address and the authorization header are written only, never shown or put into the
 * component state (NF-177). The section appears once the exchange was switched on (IX-01).
 */
class ExchangeSourceResource extends Resource
{
    protected static ?string $model = ExchangeSource::class;

    /** Russian labels are sentence case: «Журнал правил», not «Журнал Правил». */
    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $slug = 'exchange';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowPathRoundedSquare;

    protected static ?int $navigationSort = 30;

    protected static bool $isGloballySearchable = false;

    public static function canViewAny(): bool
    {
        return app(ExchangeFeatures::class)->seen() && app(PermissionService::class)->allowsCurrent('exchange.view');
    }

    public static function canCreate(): bool
    {
        return static::canViewAny() && app(PermissionService::class)->allowsCurrent('exchange.manage')
            && ExchangeSource::query()->count() < ExchangeSources::LIMIT;
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('integrations.navigation.group');
    }

    public static function getNavigationBadge(): ?string
    {
        $features = app(ExchangeFeatures::class);

        return $features->importEnabled() || $features->ordersEnabled() ? null : __('integrations.exchange.off_badge');
    }

    public static function getNavigationLabel(): string
    {
        return __('integrations.exchange.title');
    }

    public static function getModelLabel(): string
    {
        return __('integrations.exchange.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('integrations.exchange.title');
    }

    public static function form(Schema $schema): Schema
    {
        $isUrl = fn (Get $get): bool => self::value($get('kind')) === ExchangeSourceKind::Url->value;

        return $schema->components([
            TextInput::make('name')->label(__('integrations.exchange.fields.name'))->required()->maxLength(255),
            Select::make('kind')->label(__('integrations.exchange.fields.kind'))->helperText(__('integrations.exchange.hints.kind'))->options(self::options('kinds', ExchangeSourceKind::cases()))
                ->default(ExchangeSourceKind::Url->value)->selectablePlaceholder(false)->live()->required(),
            TextInput::make('url')
                ->label(__('integrations.exchange.fields.url'))
                ->helperText(fn (?ExchangeSource $record): string => __('integrations.exchange.hints.url').($record?->url_host === null ? '' : ' '.__('integrations.exchange.hints.url_saved', ['host' => $record->url_host])))
                ->maxLength(2048)
                ->autocomplete(false)
                ->visible($isUrl),
            Select::make('auth_header_name')
                ->label(__('integrations.exchange.fields.auth_header_name'))->helperText(__('integrations.exchange.hints.auth_header_name'))
                ->options(array_combine(ExchangeSources::HEADER_NAMES, ExchangeSources::HEADER_NAMES))
                ->placeholder(__('integrations.exchange.hints.no_header'))
                ->live()
                ->visible($isUrl),
            TextInput::make('auth_header_value')
                ->label(__('integrations.exchange.fields.auth_header_value'))
                ->helperText(__('integrations.exchange.hints.auth_header_value'))
                ->password()
                ->autocomplete('new-password')
                ->maxLength(ExchangeSources::HEADER_VALUE_MAX)
                ->visible(fn (Get $get): bool => $isUrl($get) && filled($get('auth_header_name'))),
            Text::make(fn (?ExchangeSource $record): string => $record !== null && $record->kind === ExchangeSourceKind::Folder
                ? __('integrations.exchange.hints.folder', ['path' => app(ExchangePaths::class)->folder($record)])
                : __('integrations.exchange.hints.folder_new'))
                ->visible(fn (Get $get): bool => ! $isUrl($get)),
            Select::make('format')->label(__('integrations.exchange.fields.format'))->helperText(__('integrations.exchange.hints.format'))->options(self::options('formats', ExchangeFormat::cases()))
                ->default(ExchangeFormat::Xlsx->value)->selectablePlaceholder(false)->live()->required(),
            Text::make(__('integrations.exchange.hints.commerceml'))->visible(fn (Get $get): bool => self::value($get('format')) === ExchangeFormat::CommerceMl->value),
            Select::make('mode')->label(__('integrations.exchange.fields.mode'))->helperText(__('integrations.exchange.hints.mode'))
                ->options([ImportMode::PricesStock->value => ImportMode::PricesStock->label(), ImportMode::CreateUpdate->value => ImportMode::CreateUpdate->label()])
                ->default(ImportMode::PricesStock->value)->selectablePlaceholder(false)->required(),
            Select::make('schedule')->label(__('integrations.exchange.fields.schedule'))->helperText(__('integrations.exchange.hints.schedule'))->options(self::options('schedules', ExchangeSchedule::cases()))
                ->default(ExchangeSchedule::Hourly->value)->selectablePlaceholder(false)->live()->required(),
            Select::make('daily_at')->label(__('integrations.exchange.fields.daily_at'))->helperText(__('integrations.exchange.hints.daily_at'))
                ->options(array_map(fn (int $hour): string => sprintf('%02d:00', $hour), range(0, 23)))
                ->default(3)
                ->visible(fn (Get $get): bool => self::value($get('schedule')) === ExchangeSchedule::Daily->value),
            Select::make('missing_units')->label(__('integrations.exchange.fields.missing_units'))->helperText(__('integrations.exchange.hints.missing_units'))->options(self::options('missing_units', ExchangeMissingUnits::cases()))
                ->default(ExchangeMissingUnits::Keep->value)->selectablePlaceholder(false)->required(),
            Select::make('empty_cell_policy')->label(__('integrations.exchange.fields.empty_cell_policy'))->helperText(__('integrations.exchange.hints.empty_cell_policy'))->options(EmptyCellPolicy::options())
                ->default(EmptyCellPolicy::Keep->value)->selectablePlaceholder(false)->required(),
            Toggle::make('stock_minus_open')->label(__('integrations.exchange.fields.stock_minus_open'))->helperText(__('integrations.exchange.hints.stock_minus_open')),
            Toggle::make('is_active')->label(__('integrations.exchange.fields.is_active'))->helperText(__('integrations.exchange.hints.is_active'))->default(true),
            Text::make(__('integrations.exchange.hints.transports')),
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return EmptyState::apply($table, 'exchange_sources', [CreateAction::make()])
            ->defaultSort('id')
            ->columns([
                TextColumn::make('name')->label(__('integrations.exchange.fields.name')),
                TextColumn::make('kind')->label(__('integrations.exchange.fields.kind'))
                    ->formatStateUsing(fn (ExchangeSourceKind $state): string => __('integrations.exchange.kinds.'.$state->value))
                    ->description(fn (ExchangeSource $record): ?string => $record->url_host),
                TextColumn::make('schedule')->label(__('integrations.exchange.fields.schedule'))
                    ->formatStateUsing(fn (ExchangeSchedule $state): string => __('integrations.exchange.schedules.'.$state->value)),
                TextColumn::make('state')->label(__('integrations.exchange.columns.state'))->badge()
                    ->state(fn (ExchangeSource $record): string => self::stateLabel($record))
                    ->color(fn (ExchangeSource $record): string => match (true) {
                        $record->paused_at !== null => 'danger',
                        ! $record->is_active || empty($record->mapping) || self::awaiting($record) !== null => 'warning',
                        default => 'success',
                    }),
                TextColumn::make('last_checked_at')->label(__('integrations.exchange.columns.last_checked'))->dateTime()->placeholder('—'),
                TextColumn::make('last_changed_at')->label(__('integrations.exchange.columns.last_changed'))->dateTime()->placeholder('—'),
            ])
            ->recordActions([
                self::decisionAction(),
                self::checkAction(),
                self::sampleAction(),
                self::pauseAction(),
                self::resumeAction(),
                EditAction::make(),
            ]);
    }

    public static function checkAction(): Action
    {
        return Action::make('check')
            ->label(__('integrations.exchange.actions.check'))
            ->icon(Heroicon::OutlinedArrowPath)
            ->authorize(fn (ExchangeSource $record): bool => Gate::allows('update', $record))
            ->disabled(fn (ExchangeSource $record): bool => ! app(ExchangeFeatures::class)->importEnabled() || $record->paused_at !== null || ! $record->is_active || empty($record->mapping))
            ->action(function (ExchangeSource $record): void {
                FetchExchangeFile::dispatch($record->id);
                Notification::make()->success()->title(__('integrations.exchange.notifications.queued'))->send();
            });
    }

    /**
     * «Загрузить образец» (and later «Изменить сопоставление»): the mapping step of the import wizard.
     */
    public static function sampleAction(): Action
    {
        return Action::make('sample')
            ->label(fn (ExchangeSource $record): string => __(empty($record->mapping) ? 'integrations.exchange.actions.sample' : 'integrations.exchange.actions.mapping'))
            ->icon(Heroicon::OutlinedTableCells)
            ->authorize(fn (ExchangeSource $record): bool => Gate::allows('update', $record) && ImportResource::canCreate())
            ->action(function (ExchangeSource $record, Action $action): void {
                try {
                    $import = app(ExchangeSources::class)->sample(self::actor(), $record);
                } catch (ValidationException $e) {
                    Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();

                    return;
                }

                $action->redirect(ImportResource::getUrl('create').'?import='.$import->id);
            });
    }

    public static function pauseAction(): Action
    {
        return Action::make('pause')
            ->label(__('integrations.exchange.actions.pause'))
            ->icon(Heroicon::OutlinedPause)
            ->visible(fn (ExchangeSource $record): bool => $record->paused_at === null)
            ->authorize(fn (ExchangeSource $record): bool => Gate::allows('update', $record))
            ->action(fn (ExchangeSource $record) => app(ExchangeSources::class)->pause(self::actor(), $record));
    }

    public static function resumeAction(): Action
    {
        return Action::make('resume')
            ->label(__('integrations.exchange.actions.resume'))
            ->icon(Heroicon::OutlinedPlay)
            ->visible(fn (ExchangeSource $record): bool => $record->paused_at !== null)
            ->authorize(fn (ExchangeSource $record): bool => Gate::allows('update', $record))
            ->action(fn (ExchangeSource $record) => app(ExchangeSources::class)->resume(self::actor(), $record));
    }

    public static function decisionAction(): Action
    {
        return Action::make('decision')
            ->label(__('integrations.exchange.actions.decide'))
            ->icon(Heroicon::OutlinedExclamationTriangle)
            ->color('warning')
            ->visible(fn (ExchangeSource $record): bool => self::awaiting($record) !== null && ImportResource::canViewAny())
            ->url(fn (ExchangeSource $record): ?string => ($import = self::awaiting($record)) === null ? null : ImportResource::getUrl('view', ['record' => $import]));
    }

    public static function stateLabel(ExchangeSource $record): string
    {
        return match (true) {
            $record->paused_at !== null => __('integrations.exchange.states.paused_'.($record->pause_reason->value ?? 'manual')),
            ! $record->is_active => __('integrations.exchange.states.off'),
            empty($record->mapping) => __('integrations.exchange.states.no_mapping'),
            self::awaiting($record) !== null => __('import.statuses.awaiting_decision'),
            $record->failures_in_row > 0 => __('integrations.exchange.states.failing', ['count' => $record->failures_in_row]),
            default => __('integrations.exchange.states.working'),
        };
    }

    private static function awaiting(ExchangeSource $record): ?Import
    {
        return once(fn (): ?Import => $record->imports()->where('status', ImportStatus::AwaitingDecision->value)->orderByDesc('id')->first());
    }

    /**
     * @param  list<BackedEnum>  $cases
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

    private static function value(mixed $state): mixed
    {
        return $state instanceof BackedEnum ? $state->value : $state;
    }

    private static function actor(): User
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListExchangeSources::route('/'),
            'create' => CreateExchangeSource::route('/create'),
            'edit' => EditExchangeSource::route('/{record}/edit'),
        ];
    }
}
