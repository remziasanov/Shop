<?php

declare(strict_types=1);

namespace App\Filament\Resources\StockMovements;

use App\Enums\StatusChangeSource;
use App\Enums\StockDocumentType;
use App\Enums\StockMovementReason;
use App\Filament\Resources\StockMovements\Pages\ListStockMovements;
use App\Filament\Resources\StockMovements\Tables\StockMovementsTable;
use App\Filament\Support\EmptyState;
use App\Http\Middleware\RequireWarehouseFeature;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Bundles\BundleFeatures;
use App\Services\Stock\StockMovementQuery;
use App\Settings\WarehouseSettings;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Panel;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * «Склад → Движение остатков» (SJ-13): the read-only journal. It exists only while the switch is on (SJ-10): routes
 * answer 404 otherwise; without `stock_movements.view` they answer 403.
 */
class StockMovementResource extends Resource
{
    protected static ?string $model = StockMovement::class;

    protected static bool $hasTitleCaseModelLabel = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsUpDown;

    protected static ?string $slug = 'stock-movements';

    protected static ?int $navigationSort = 10;

    protected static bool $isGloballySearchable = false;

    public static function getRouteMiddleware(Panel $panel): string|array
    {
        return [RequireWarehouseFeature::class.':journal_enabled'];
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('shop.navigation.warehouse');
    }

    public static function getModelLabel(): string
    {
        return __('stock_journal.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('stock_journal.title');
    }

    public static function canAccess(): bool
    {
        return app(WarehouseSettings::class)->journal_enabled && parent::canAccess();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return EmptyState::apply(StockMovementsTable::configure($table, withProduct: true), 'stock_movements', [], ['period' => fn (array $state): bool => ($state['preset'] ?? StockMovementQuery::DEFAULT_PRESET) !== StockMovementQuery::DEFAULT_PRESET])
            ->defaultSort(fn (Builder $query, ListStockMovements $livewire): Builder => StockMovementQuery::newestFirst($query, $livewire->movementParams()))
            ->modifyQueryUsing(function (Builder $query, ListStockMovements $livewire): Builder {
                /** @var Builder<StockMovement> $query */
                return StockMovementQuery::apply(StockMovementsTable::eagerLoad($query, true), $livewire->movementParams());
            })
            ->filters(self::filters());
    }

    /**
     * The filters only hold their state: the query is built from it by {@see StockMovementQuery}.
     *
     * @return list<Filter|SelectFilter>
     */
    private static function filters(): array
    {
        $none = fn (Builder $query): Builder => $query;

        return [
            Filter::make('period')
                ->schema([
                    Select::make('preset')
                        ->label(__('stock_journal.filters.period'))
                        ->options(array_combine(StockMovementQuery::PRESETS, array_map(fn (string $preset): string => __('stock_journal.periods.'.$preset), StockMovementQuery::PRESETS)))
                        ->default(StockMovementQuery::DEFAULT_PRESET)
                        ->selectablePlaceholder(false)
                        ->live(),
                    DatePicker::make('from')
                        ->label(__('stock_journal.filters.from'))
                        ->visible(fn (Get $get): bool => $get('preset') === 'custom'),
                    DatePicker::make('until')
                        ->label(__('stock_journal.filters.until'))
                        ->visible(fn (Get $get): bool => $get('preset') === 'custom'),
                ])
                ->query($none)
                ->indicateUsing(function (array $data): array {
                    $period = StockMovementQuery::period($data);

                    return [Indicator::make(__('stock_journal.filters.period_indicator', ['from' => date('d.m.Y', (int) strtotime($period['from'])), 'until' => date('d.m.Y', (int) strtotime($period['until']))]))->removable(false)];
                }),
            SelectFilter::make('reason')
                ->label(__('stock_journal.table.reason'))
                ->multiple()
                ->options(StockMovementReason::options())
                ->query($none),
            SelectFilter::make('source_type')
                ->label(__('stock_journal.filters.document_type'))
                ->options(StockDocumentType::options())
                ->query($none),
            SelectFilter::make('user_id')
                ->label(__('stock_journal.filters.user'))
                ->options(fn (): array => User::query()->orderBy('name')->pluck('name', 'id')->all())
                ->query($none),
            SelectFilter::make('actor')
                ->label(__('stock_journal.filters.actor'))
                ->options(StatusChangeSource::options())
                ->query($none),
            SelectFilter::make('change')
                ->label(__('stock_journal.filters.change'))
                ->options(['stock' => __('stock_journal.filters.change_stock'), 'reserve' => __('stock_journal.filters.change_reserve')])
                ->query($none),
            SelectFilter::make('direction')
                ->label(__('stock_journal.filters.direction'))
                ->options(['down' => __('stock_journal.filters.down'), 'up' => __('stock_journal.filters.up')])
                ->query($none),
            SelectFilter::make('bundle')
                ->label(__('bundles.journal.filter'))
                ->options(['yes' => __('bundles.journal.only')])
                ->visible(fn (): bool => app(BundleFeatures::class)->used())
                ->query($none),
            // Set by links (history of a unit, movements of a document).
            Filter::make('unit')
                ->schema([Hidden::make('product_id'), Hidden::make('variant_id')])
                ->query($none)
                ->indicateUsing(fn (array $data): array => filled($data['product_id'] ?? null) || filled($data['variant_id'] ?? null)
                    ? [Indicator::make(__('stock_journal.filters.unit_indicator'))->removeField('product_id')->removeField('variant_id')]
                    : []),
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStockMovements::route('/'),
        ];
    }
}
