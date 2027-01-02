<?php

declare(strict_types=1);

namespace App\Filament\Resources\PriceHistory;

use App\Enums\PriceChangeSource;
use App\Filament\Resources\PriceHistory\Pages\ListPriceHistory;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Support\EmptyState;
use App\Models\CustomerGroup;
use App\Models\PriceHistory;
use App\Models\Product;
use App\Services\B2b\PriceLists\PriceListRows;
use App\Services\Integrations\Exchange\ExchangeFeatures;
use App\Services\Pricing\ContractPrices;
use App\Services\Pricing\PriceHistoryRecorder;
use App\Services\Search\SearchNormalizer;
use App\Services\Users\PermissionService;
use App\Support\Money;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Read-only price history (PR-06, AD-03 group «Цены»).
 */
class PriceHistoryResource extends Resource
{
    protected static ?string $model = PriceHistory::class;

    protected static bool $hasTitleCaseModelLabel = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    protected static ?string $slug = 'price-history';

    protected static ?int $navigationSort = 20;

    /** GP-16: exact group prices and quantity tiers. */
    public const GROUP_FIELDS = ['group_price', 'group_tier'];

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('shop.navigation.prices');
    }

    public static function getModelLabel(): string
    {
        return __('admin_pricing.history.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin_pricing.history.plural');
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

    public static function table(Table $table): Table
    {
        return EmptyState::apply($table, 'price_history')
            ->modifyQueryUsing(fn (Builder $query): Builder => self::visibleRows($query)->with(['product:id,name,sku', 'user:id,name', 'group:id,name', 'apiToken:id,name', 'priceList:id,name'])
                // IX-10: the source of an automatic import; nothing is read while the exchange was never on.
                ->when(app(ExchangeFeatures::class)->seen(), fn (Builder $q): Builder => $q->with(['import:id,user_id,exchange_source_id', 'import.exchangeSource:id,name'])))
            ->columns([
                TextColumn::make('created_at')
                    ->label(__('admin_pricing.history.columns.created_at'))
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('product.name')
                    ->label(__('admin_pricing.history.columns.product'))
                    ->description(fn (PriceHistory $record): ?string => $record->product->sku ?? null)
                    ->url(fn (PriceHistory $record): string => ProductResource::getUrl('edit', ['record' => $record->product_id]))
                    ->wrap(),
                TextColumn::make('field')
                    ->label(__('admin_pricing.history.columns.field'))
                    ->formatStateUsing(fn (string $state): string => self::fieldLabel($state))
                    // CP-08: a change of a price list row names the list.
                    ->description(fn (PriceHistory $record): ?string => $record->priceList?->name),
                TextColumn::make('group.name')
                    ->label(__('admin_group_prices.history.group'))
                    ->placeholder('—'),
                TextColumn::make('min_qty')
                    ->label(__('admin_group_prices.history.min_qty'))
                    ->placeholder('—')
                    ->alignEnd(),
                TextColumn::make('change')
                    ->label(__('admin_pricing.history.columns.change'))
                    ->state(fn (PriceHistory $record): string => self::change($record))
                    ->html(false),
                TextColumn::make('source')
                    ->label(__('admin_pricing.history.columns.source'))
                    ->badge()
                    ->formatStateUsing(fn (PriceChangeSource|string $state): string => ($state instanceof PriceChangeSource ? $state : PriceChangeSource::from($state))->label()),
                TextColumn::make('user.name')
                    ->label(__('admin_pricing.history.columns.user'))
                    // API-08: a change made with a token shows «API: token name».
                    ->state(fn (PriceHistory $record): ?string => $record->api_token_id !== null && $record->apiToken !== null
                        ? __('api.source', ['name' => $record->apiToken->name])
                        : ($record->user->name ?? self::exchangeSource($record)))
                    ->placeholder('—'),
            ])
            ->filters([
                Filter::make('product')
                    ->schema([
                        TextInput::make('search')->label(__('admin_pricing.history.filters.product')),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $search = trim((string) ($data['search'] ?? ''));

                        $like = '%'.app(SearchNormalizer::class)->escapeLike($search).'%';

                        return $search === ''
                            ? $query
                            : $query->whereIn('product_id', Product::withTrashed()
                                ->where(fn (Builder $w) => $w->whereRaw("name like ? escape '!'", [$like])->orWhereRaw("sku like ? escape '!'", [$like]))
                                ->select('id'));
                    })
                    ->indicateUsing(fn (array $data): array => filled($data['search'] ?? null)
                        ? [__('admin_pricing.history.filters.product').': '.$data['search']]
                        : []),
                SelectFilter::make('field')
                    ->label(__('admin_pricing.history.columns.field'))
                    ->options(self::fieldOptions()),
                SelectFilter::make('customer_group_id')
                    ->label(__('admin_group_prices.history.group'))
                    ->options(fn (): array => CustomerGroup::query()->ordered()->pluck('name', 'id')->all()),
                SelectFilter::make('source')
                    ->label(__('admin_pricing.history.columns.source'))
                    // «Приёмка» (RC-07) joins the filter together with the receiving itself.
                    ->options(PriceChangeSource::options()),
                Filter::make('period')
                    ->schema([
                        DatePicker::make('from')->label(__('admin_pricing.history.filters.from')),
                        DatePicker::make('until')->label(__('admin_pricing.history.filters.until')),
                    ])
                    ->columns(2)
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when(filled($data['from'] ?? null), fn (Builder $q) => $q->where('created_at', '>=', $data['from'].' 00:00:00'))
                        ->when(filled($data['until'] ?? null), fn (Builder $q) => $q->where('created_at', '<=', $data['until'].' 23:59:59'))),
            ])
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('created_at')->orderByDesc('id'))
            ->recordActions([])
            ->toolbarActions([]);
    }

    /**
     * CP-08, NF-174: contract price changes are shown only with `price_lists.view`.
     *
     * @template TQuery of Builder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function visibleRows(Builder $query): Builder
    {
        return self::seesContractPrices() ? $query : $query->where('field', '!=', PriceListRows::HISTORY_FIELD);
    }

    private static function seesContractPrices(): bool
    {
        return app(PermissionService::class)->allowsCurrent('price_lists.view');
    }

    /**
     * IX-10: «Обмен: название источника» for a price set by an automatic import.
     */
    private static function exchangeSource(PriceHistory $record): ?string
    {
        if ($record->import_id === null || ! app(ExchangeFeatures::class)->seen() || $record->import?->exchangeSource === null) {
            return null;
        }

        return __('integrations.exchange.journal_source', ['name' => $record->import->exchangeSource->name]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPriceHistory::route('/'),
        ];
    }

    /**
     * «Базовая цена», «Закупочная цена», … for a history field name.
     */
    public static function fieldLabel(string $field): string
    {
        if ($field === PriceListRows::HISTORY_FIELD) {
            return __('b2b.price_lists.history_field');
        }

        if (in_array($field, self::GROUP_FIELDS, true)) {
            return __('admin_group_prices.history.fields.'.$field);
        }

        return in_array($field, PriceHistoryRecorder::TRACKED_FIELDS, true)
            ? __('admin_pricing.history.fields.'.$field)
            : $field;
    }

    /**
     * @return array<string, string>
     */
    public static function fieldOptions(): array
    {
        $options = [];

        $contract = app(ContractPrices::class)->enabled() && self::seesContractPrices() ? [PriceListRows::HISTORY_FIELD] : [];

        foreach ([...PriceHistoryRecorder::TRACKED_FIELDS, ...self::GROUP_FIELDS, ...$contract] as $field) {
            $options[$field] = self::fieldLabel($field);
        }

        return $options;
    }

    /**
     * «1 000 ₽ → 1 200 ₽»; a missing value (price set or cleared) shows as «—».
     */
    public static function change(PriceHistory $record): string
    {
        $format = fn (?string $value): string => $value === null ? '—' : Money::format(Money::fromRubles($value));

        return $format($record->old_value).' → '.$format($record->new_value);
    }
}
