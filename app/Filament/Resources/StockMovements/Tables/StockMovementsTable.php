<?php

declare(strict_types=1);

namespace App\Filament\Resources\StockMovements\Tables;

use App\Enums\StockDocumentType;
use App\Models\Order;
use App\Models\StockMovement;
use App\Services\Users\PermissionService;
use App\Settings\WarehouseSettings;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Route;
use WeakMap;

/**
 * The columns of the stock journal (SJ-12, SJ-13): newest first, 25 rows, no total count. Every page costs one query
 * for the rows and one each for the products and the staff names.
 */
final class StockMovementsTable
{
    public static function configure(Table $table, bool $withProduct): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->paginationMode(PaginationMode::Simple)
            ->paginated([25])
            ->defaultPaginationPageOption(25)
            ->splitSearchTerms(false)
            ->columns(self::columns($withProduct));
    }

    /**
     * @param  Builder<StockMovement>  $query
     * @return Builder<StockMovement>
     */
    public static function eagerLoad(Builder $query, bool $withProduct): Builder
    {
        return $query->with(['user:id,name', ...($withProduct ? ['product' => fn ($product) => $product->select('id', 'name', 'deleted_at')] : [])]);
    }

    /**
     * @return list<TextColumn>
     */
    private static function columns(bool $withProduct): array
    {
        return [
            TextColumn::make('created_at')
                ->label(__('stock_journal.table.date'))
                ->dateTime('d.m.Y H:i'),
            ...($withProduct ? [
                TextColumn::make('sku')
                    ->label(__('stock_journal.table.sku'))
                    // The query is applied by the page (StockMovementQuery): here only the search box appears.
                    ->searchable(query: fn (Builder $query): Builder => $query),
                TextColumn::make('product.name')
                    ->label(__('stock_journal.table.product'))
                    ->placeholder('—')
                    ->wrap(),
            ] : []),
            TextColumn::make('variant_label')
                ->label(__('stock_journal.table.variant'))
                ->placeholder('—')
                ->wrap(),
            TextColumn::make('reason')
                ->label(__('stock_journal.table.reason'))
                ->formatStateUsing(fn (StockMovement $record): string => $record->reason->label())
                // BN-36.
                ->description(fn (StockMovement $record): ?string => $record->bundle_qty === null ? null : __('bundles.journal.in_bundle', ['qty' => $record->bundle_qty, 'skus' => $record->bundle_skus]))
                ->wrap(),
            TextColumn::make('source_number')
                ->label(__('stock_journal.table.document'))
                ->state(fn (StockMovement $record): ?string => $record->documentTitle())
                ->url(fn (StockMovement $record, HasTable $livewire): ?string => self::documentUrl($record, self::orderKeys($livewire)))
                ->placeholder('—'),
            TextColumn::make('stock_before')
                ->label(__('stock_journal.table.before'))
                ->placeholder(__('stock_journal.table.untracked'))
                ->alignEnd(),
            TextColumn::make('stock_delta')
                ->label(__('stock_journal.table.delta'))
                ->formatStateUsing(fn (int $state): string => $state > 0 ? '+'.$state : (string) $state)
                ->color(fn (int $state): string => match (true) {
                    $state > 0 => 'success',
                    $state < 0 => 'danger',
                    default => 'gray',
                })
                ->description(fn (StockMovement $record): ?string => $record->stock_delta === 0 && $record->reserved_delta !== 0 ? __('stock_journal.table.reserve_only') : null)
                ->alignEnd(),
            TextColumn::make('stock_after')
                ->label(__('stock_journal.table.after'))
                ->placeholder(__('stock_journal.table.untracked'))
                ->alignEnd(),
            TextColumn::make('reserved_after')
                ->label(__('stock_journal.table.reserve'))
                ->state(fn (StockMovement $record): string => $record->reserved_delta === 0 ? (string) $record->reserved_after : $record->reserved_before.' → '.$record->reserved_after)
                ->alignEnd(),
            TextColumn::make('available')
                ->label(__('stock_journal.table.available'))
                ->state(fn (StockMovement $record): ?int => $record->availableAfter())
                ->placeholder('—')
                ->alignEnd(),
            TextColumn::make('user.name')
                ->label(__('stock_journal.table.who'))
                ->state(fn (StockMovement $record): string => $record->user->name ?? $record->actor->label()),
            TextColumn::make('comment')
                ->label(__('stock_journal.table.comment'))
                ->placeholder('—')
                ->wrap(),
        ];
    }

    /**
     * The route keys of the requests named on the page, one query for the whole page.
     *
     * @return array<int, string>
     */
    private static function orderKeys(HasTable $livewire): array
    {
        static $memo = null;
        $memo ??= new WeakMap;
        $records = $livewire->getTableRecords();

        // Keyed by the page's records: a new page or filter gives a new collection.
        return $memo[$records] ??= self::keysOf(collect($records->all())
            ->filter(fn (StockMovement $movement): bool => $movement->source_type === StockDocumentType::Order)
            ->pluck('source_id')->filter()->unique()->values()->all());
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    private static function keysOf(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $column = (new Order)->getRouteKeyName();

        return Order::withTrashed()->whereIn('id', $ids)->pluck($column, 'id')->all();
    }

    /**
     * A link to the document when the staff member may see it (SJ-12); otherwise only the number is shown.
     *
     * @param  array<int, string>|null  $orderKeys  route keys of requests by id, when the page has them
     */
    public static function documentUrl(StockMovement $movement, ?array $orderKeys = null): ?string
    {
        if ($movement->source_type === null || $movement->source_id === null) {
            return null;
        }

        [$route, $permission, $allowed] = match ($movement->source_type) {
            StockDocumentType::Order => ['filament.admin.resources.orders.view', 'orders.view', true],
            // API-07: the document is the request of a token, there is no page of it.
            StockDocumentType::Api => ['', '', false],
            StockDocumentType::Import => ['filament.admin.resources.imports.view', 'imports.view', true],
            StockDocumentType::Receipt => ['filament.admin.resources.stock-receipts.view', 'stock_receipts.view', app(WarehouseSettings::class)->receiving_enabled],
            StockDocumentType::Stocktake => ['filament.admin.resources.stocktakes.view', 'stocktakes.view', app(WarehouseSettings::class)->stocktaking_enabled],
            StockDocumentType::CustomerReturn => ['filament.admin.resources.order-returns.view', 'returns.view', app(WarehouseSettings::class)->returns_enabled],
        };

        // A resource of a later part of the stage may not exist yet.
        if (! $allowed || ! Route::has($route) || ! app(PermissionService::class)->allowsCurrent($permission)) {
            return null;
        }

        $key = $movement->source_id;

        if ($movement->source_type === StockDocumentType::Order) {
            $key = ($orderKeys ?? self::keysOf([$movement->source_id]))[$movement->source_id] ?? null;
        }

        return $key === null ? null : route($route, ['record' => $key]);
    }
}
