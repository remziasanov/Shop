<?php

declare(strict_types=1);

namespace App\Filament\Resources\Stocktakes;

use App\Enums\StocktakeScope;
use App\Enums\StocktakeStatus;
use App\Filament\Resources\Stocktakes\Pages\CountStocktake;
use App\Filament\Resources\Stocktakes\Pages\ListStocktakes;
use App\Filament\Resources\Stocktakes\Pages\StocktakeDiscrepancies;
use App\Filament\Resources\Stocktakes\Pages\ViewStocktake;
use App\Filament\Support\EmptyState;
use App\Http\Middleware\EnsureStocktakingEnabled;
use App\Models\Stocktake;
use App\Services\Warehouse\StocktakeService;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

/**
 * IV-01: stocktakes, group «Склад». Nothing of it exists while the switch is off.
 */
class StocktakeResource extends Resource
{
    protected static ?string $model = Stocktake::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static ?int $navigationSort = 30;

    protected static ?string $slug = 'stocktakes';

    protected static bool $isGloballySearchable = false;

    protected static string|array $routeMiddleware = [EnsureStocktakingEnabled::class];

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('shop.navigation.warehouse');
    }

    public static function getModelLabel(): string
    {
        return __('stocktaking.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('stocktaking.plural');
    }

    public static function canAccess(): bool
    {
        return app(StocktakeService::class)->enabled() && parent::canAccess();
    }

    public static function statusColor(StocktakeStatus $status): string
    {
        return match ($status) {
            StocktakeStatus::Draft => 'info',
            StocktakeStatus::Loading, StocktakeStatus::Posting => 'warning',
            StocktakeStatus::Posted => 'success',
        };
    }

    public static function table(Table $table): Table
    {
        return EmptyState::apply($table, 'stocktakes')
            ->modifyQueryUsing(fn ($query) => $query->with('createdBy:id,name'))
            ->columns([
                TextColumn::make('number')->label(__('stocktaking.fields.number'))->searchable()->weight('bold'),
                TextColumn::make('status')->label(__('stocktaking.fields.status'))->badge()
                    ->formatStateUsing(fn (StocktakeStatus $state): string => $state->label())
                    ->color(fn (StocktakeStatus $state): string => self::statusColor($state)),
                TextColumn::make('created_at')->label(__('stocktaking.fields.created_at'))->dateTime('d.m.Y H:i')->visibleFrom('md'),
                TextColumn::make('scope')->label(__('stocktaking.fields.scope'))->visibleFrom('md')
                    ->formatStateUsing(fn (StocktakeScope $state): string => $state->label()),
                TextColumn::make('lines_counted')->label(__('stocktaking.fields.counted'))
                    ->formatStateUsing(fn (int $state, Stocktake $record): string => $state.' / '.$record->lines_total),
                TextColumn::make('createdBy.name')->label(__('stocktaking.fields.created_by'))->placeholder('—')->visibleFrom('lg'),
            ])
            ->defaultSort('id', 'desc')
            ->recordUrl(fn (Stocktake $record): string => self::getUrl('view', ['record' => $record]));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStocktakes::route('/'),
            'view' => ViewStocktake::route('/{record}'),
            'count' => CountStocktake::route('/{record}/count'),
            'report' => StocktakeDiscrepancies::route('/{record}/report'),
        ];
    }
}
