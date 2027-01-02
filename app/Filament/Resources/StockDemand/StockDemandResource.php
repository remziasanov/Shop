<?php

declare(strict_types=1);

namespace App\Filament\Resources\StockDemand;

use App\Filament\Pages\BackInStockCluster;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\StockDemand\Pages\ListStockDemand;
use App\Filament\Support\EmptyState;
use App\Models\ProductVariant;
use App\Models\StockSubscription;
use App\Services\Catalog\CategoryTree;
use App\Services\Variants\VariantLabel;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * BS-10, the «Товары» tab: what is waited for most, one row per product or variant. Read only.
 */
class StockDemandResource extends Resource
{
    protected static ?string $model = StockSubscription::class;

    protected static ?string $cluster = BackInStockCluster::class;

    protected static ?int $navigationSort = 10;

    protected static ?string $slug = 'products';

    protected static bool $isGloballySearchable = false;

    public static function getNavigationLabel(): string
    {
        return __('back_in_stock.admin.tabs.products');
    }

    public static function getModelLabel(): string
    {
        return __('back_in_stock.admin.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('back_in_stock.admin.plural');
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    /**
     * The waiting requests grouped by unit, as a derived table: sorting and pagination work on the groups
     * (portable to MySQL 5.7, no window functions).
     */
    public static function getEloquentQuery(): Builder
    {
        $groups = StockSubscription::query()
            ->waiting()
            // The cast gives the column a numeric type: SQLite would not match the string record key of the table otherwise.
            ->selectRaw('cast(min(id) as signed) as id, product_id, variant_id, count(*) as waiting, min(created_at) as first_at')
            ->groupBy('product_id', 'variant_id');

        return parent::getEloquentQuery()->fromSub($groups, 'stock_subscriptions');
    }

    public static function table(Table $table): Table
    {
        return EmptyState::apply($table, 'stock_demand')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['product', 'variant']))
            ->defaultSort('waiting', 'desc')
            ->recordUrl(fn (StockSubscription $record): ?string => $record->product !== null && Gate::allows('update', $record->product)
                ? ProductResource::getUrl('edit', ['record' => $record->product_id])
                : null)
            ->columns([
                TextColumn::make('product.name')
                    ->label(__('back_in_stock.admin.columns.product'))
                    ->wrap(),
                TextColumn::make('variant_label')
                    ->label(__('back_in_stock.admin.columns.variant'))
                    ->state(fn (StockSubscription $record, HasTable $livewire): ?string => self::variantLabels($livewire)[$record->variant_id] ?? null)
                    ->placeholder('—'),
                TextColumn::make('sku')
                    ->label(__('back_in_stock.admin.columns.sku'))
                    ->state(fn (StockSubscription $record): ?string => $record->variant_id !== null ? $record->variant?->sku : $record->product?->sku)
                    ->placeholder('—'),
                TextColumn::make('waiting')
                    ->label(__('back_in_stock.admin.columns.waiting'))
                    ->numeric()
                    ->sortable(),
                TextColumn::make('first_at')
                    ->label(__('back_in_stock.admin.columns.first_at'))
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('available')
                    ->label(__('back_in_stock.admin.columns.available'))
                    ->state(function (StockSubscription $record): string {
                        $unit = $record->variant_id !== null ? $record->variant : $record->product;

                        if ($unit === null) {
                            return '—';
                        }

                        $available = $unit->availableQty();

                        return $available === null ? __('back_in_stock.admin.untracked') : (string) max(0, $available);
                    }),
            ])
            ->filters([
                SelectFilter::make('category')
                    ->label(__('back_in_stock.admin.filters.category'))
                    ->options(fn (): array => app(CategoryTree::class)->indentedOptions())
                    ->searchable()
                    ->query(function (Builder $query, array $data): Builder {
                        $id = (int) ($data['value'] ?? 0);

                        return $id > 0
                            ? $query->whereHas('product', fn (Builder $q) => $q->whereIn('category_id', app(CategoryTree::class)->descendantIds($id)))
                            : $query;
                    }),
                Filter::make('in_stock')
                    ->label(__('back_in_stock.admin.filters.in_stock'))
                    ->toggle()
                    ->query(function (Builder $query): Builder {
                        $hasStock = fn (Builder $q) => $q->whereRaw('(stock_qty is null or stock_qty > reserved_qty)');

                        return $query->where(fn (Builder $outer) => $outer
                            ->where(fn (Builder $q) => $q->whereNull('stock_subscriptions.variant_id')->whereHas('product', $hasStock))
                            ->orWhereHas('variant', $hasStock));
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStockDemand::route('/'),
        ];
    }

    /**
     * Labels of the variants on the current page, loaded at once.
     *
     * @return array<int, string>
     */
    public static function variantLabels(HasTable $livewire): array
    {
        return once(function () use ($livewire): array {
            $variants = [];

            foreach ($livewire->getTableRecords() as $record) {
                if ($record instanceof StockSubscription && $record->variant instanceof ProductVariant) {
                    $variants[] = $record->variant;
                }
            }

            return app(VariantLabel::class)->forMany($variants);
        });
    }
}
