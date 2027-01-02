<?php

declare(strict_types=1);

namespace App\Filament\Resources\Api\ApiRequests;

use App\Filament\Resources\Api\ApiRequests\Pages\ListApiRequests;
use App\Filament\Resources\Api\ApiTokens\ApiTokenResource;
use App\Filament\Support\EmptyState;
use App\Models\ApiRequest;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use UnitEnum;

/**
 * API-12, API-13: the request journal. Read only; it holds route names and counts, no bodies, SKUs or customer data.
 */
class ApiRequestResource extends Resource
{
    protected static ?string $model = ApiRequest::class;

    /** Russian labels are sentence case: «Журнал правил», not «Журнал Правил». */
    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $slug = 'api-journal';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQueueList;

    protected static ?int $navigationSort = 21;

    protected static bool $isGloballySearchable = false;

    public static function canViewAny(): bool
    {
        return ApiTokenResource::canViewAny();
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('integrations.navigation.group');
    }

    public static function getNavigationLabel(): string
    {
        return __('integrations.api.journal');
    }

    public static function getModelLabel(): string
    {
        return __('integrations.api.request');
    }

    public static function getPluralModelLabel(): string
    {
        return __('integrations.api.journal');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return EmptyState::apply($table, 'api_requests')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('token:id,name'))
            ->defaultSort('id', 'desc')
            ->defaultPaginationPageOption(50)
            ->columns([
                TextColumn::make('created_at')->label(__('integrations.api.columns.created_at'))->dateTime()->sortable(),
                TextColumn::make('token.name')->label(__('integrations.api.columns.token'))->placeholder('—'),
                TextColumn::make('method')->label(__('integrations.api.columns.method')),
                TextColumn::make('route')->label(__('integrations.api.columns.route'))->placeholder('—'),
                TextColumn::make('status')
                    ->label(__('integrations.api.columns.status'))
                    ->badge()
                    ->color(fn (ApiRequest $record): string => match (true) {
                        $record->status < 400 => 'success',
                        $record->status < 500 => 'warning',
                        default => 'danger',
                    }),
                TextColumn::make('items')->label(__('integrations.api.columns.items'))->placeholder('—'),
                TextColumn::make('changed')->label(__('integrations.api.columns.changed'))->placeholder('—'),
                TextColumn::make('duration_ms')->label(__('integrations.api.columns.duration')),
                TextColumn::make('ip')->label(__('integrations.api.columns.ip'))->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('api_token_id')->label(__('integrations.api.columns.token'))->relationship('token', 'name'),
                SelectFilter::make('status_class')
                    ->label(__('integrations.api.columns.status'))
                    ->options(collect([2, 4, 5])->mapWithKeys(fn (int $class): array => [$class => __('integrations.api.status_classes.'.$class)])->all())
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $q, string $class) => $q->whereBetween('status', [(int) $class * 100, (int) $class * 100 + 99]),
                    )),
                SelectFilter::make('route')->label(__('integrations.api.columns.route'))->options(self::routeOptions()),
                Filter::make('period')
                    ->schema([
                        DatePicker::make('from')->label(__('integrations.api.columns.from')),
                        DatePicker::make('until')->label(__('integrations.api.columns.until')),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $q, string $date) => $q->where('created_at', '>=', $date.' 00:00:00'))
                        ->when($data['until'] ?? null, fn (Builder $q, string $date) => $q->where('created_at', '<=', $date.' 23:59:59'))),
            ]);
    }

    /**
     * The names of the API routes.
     *
     * @return array<string, string>
     */
    private static function routeOptions(): array
    {
        return collect(Router::getRoutes()->getRoutes())
            ->filter(fn (Route $route): bool => str_starts_with($route->uri(), 'api/'))
            ->mapWithKeys(fn (Route $route): array => [(string) $route->getName() => (string) $route->getName()])
            ->sort()
            ->all();
    }

    public static function getPages(): array
    {
        return ['index' => ListApiRequests::route('/')];
    }
}
