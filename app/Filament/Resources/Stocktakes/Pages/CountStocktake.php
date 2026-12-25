<?php

declare(strict_types=1);

namespace App\Filament\Resources\Stocktakes\Pages;

use App\Enums\StocktakeStatus;
use App\Models\StocktakeItem;
use App\Services\Catalog\CategoryTree;
use App\Services\Warehouse\StocktakeReport;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * IV-06: counting in the admin, on a phone too. Each line is saved on its own; the scanner field adds one. A blind
 * count renders no book figure at all, so nothing of it reaches the browser.
 */
class CountStocktake extends StocktakePage implements HasTable
{
    use InteractsWithTable;

    /** The columns of a line that say nothing about the book stock. */
    private const BLIND_COLUMNS = ['id', 'stocktake_id', 'product_id', 'variant_id', 'sku', 'name', 'variant_label', 'counted_qty', 'issue'];

    protected string $view = 'filament.resources.stocktakes.count';

    public string $code = '';

    public ?string $scanResult = null;

    public bool $scanFound = false;

    /** @var array<int, true>|null */
    private ?array $ordersChanged = null;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        abort_unless($this->service()->may($this->user(), 'update'), 403);
    }

    public function scan(): void
    {
        $code = trim($this->code);
        $this->code = '';

        if ($code === '') {
            return;
        }

        $item = $this->attempt(fn () => $this->service()->addByCode($this->stocktake(), $code, $this->user()));
        $this->forgetStocktake();
        $this->scanFound = $item !== null;
        $this->scanResult = $item === null
            ? __('stocktaking.count.not_found', ['code' => $code])
            : __('stocktaking.count.added', ['name' => trim($item->name.' '.$item->variant_label), 'qty' => $item->counted_qty]);
    }

    private function ordersChanged(StocktakeItem $item): bool
    {
        if ($this->ordersChanged === null) {
            $records = $this->getTableRecords();
            $this->ordersChanged = app(StocktakeReport::class)->ordersChangedOf($this->stocktake(), $records instanceof Paginator ? $records->items() : $records);
        }

        return isset($this->ordersChanged[$item->id]);
    }

    public function table(Table $table): Table
    {
        $stocktake = $this->stocktake();
        // Blind: the book figures are not even columns.
        $withBook = ! $stocktake->hide_book_qty;

        return $table
            // IV-06: table records can be read from the browser, so a blind count does not even load the figures.
            ->query(fn (): Builder => StocktakeItem::query()
                ->when(! $withBook, fn (Builder $query) => $query->select(self::BLIND_COLUMNS))
                ->where('stocktake_id', $stocktake->id)
                ->whereNotNull('book_qty')
                ->with('variant:id,barcode'))
            ->columns([
                TextColumn::make('name')
                    ->label(__('stocktaking.fields.product'))
                    // IV-05: a mark without figures, so a blind count shows it too.
                    ->description(fn (StocktakeItem $record): string => implode(' · ', array_filter([
                        $record->sku, $record->variant_label, $record->variant?->barcode,
                        $this->ordersChanged($record) ? __('stocktaking.orders_changed.row') : null,
                    ])))
                    ->wrap()
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(fn (Builder $where) => $where
                        ->where('name', 'like', '%'.$search.'%')
                        ->orWhere('sku', 'like', '%'.$search.'%')
                        ->orWhereIn('variant_id', fn ($variants) => $variants->select('id')->from('product_variants')->where('barcode', 'like', '%'.$search.'%')))),
                ...($withBook ? [
                    TextColumn::make('book_qty')->label(__('stocktaking.fields.book'))->numeric()->alignEnd()->visibleFrom('md'),
                    TextColumn::make('in_orders_qty')->label(__('stocktaking.fields.in_orders'))->numeric()->alignEnd()->visibleFrom('md'),
                ] : []),
                TextInputColumn::make('counted_qty')
                    ->label(__('stocktaking.fields.fact'))
                    ->type('number')
                    ->inputMode('numeric')
                    ->width('7rem')
                    ->rules(['nullable', 'integer', 'min:0', 'max:1000000'])
                    ->disabled(fn (): bool => $this->stocktake()->status !== StocktakeStatus::Draft)
                    ->updateStateUsing(function (StocktakeItem $record, mixed $state): ?int {
                        $qty = $state === null || $state === '' ? null : (int) $state;
                        $this->attempt(fn () => $this->service()->setCounted($this->stocktake(), $record->id, $qty, $this->user()));
                        $this->forgetStocktake();

                        // The stored figure, so a refused save does not look saved.
                        $stored = StocktakeItem::query()->whereKey($record->id)->value('counted_qty');

                        return $stored === null ? null : (int) $stored;
                    }),
            ])
            ->defaultSort('id')
            ->defaultPaginationPageOption(25)
            ->paginationPageOptions([10, 25, 50, 100])
            ->filters([
                Filter::make('uncounted')
                    ->label(__('stocktaking.filters.uncounted'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereNull('counted_qty')),
                ...($withBook ? [
                    Filter::make('differs')
                        ->label(__('stocktaking.filters.differs'))
                        ->toggle()
                        ->query(fn (Builder $query): Builder => $query->whereNotNull('counted_qty')->whereRaw('counted_qty <> book_qty + in_orders_qty')),
                ] : []),
                SelectFilter::make('category')
                    ->label(__('stocktaking.filters.category'))
                    ->options(fn (): array => app(CategoryTree::class)->indentedOptions())
                    ->query(fn (Builder $query, array $data): Builder => blank($data['value'] ?? null) ? $query : $query->whereIn('product_id', fn ($products) => $products
                        ->select('id')->from('products')->whereIn('category_id', app(CategoryTree::class)->descendantIds((int) $data['value'])))),
            ])
            ->recordActions([
                Action::make('refresh')
                    ->label(__('stocktaking.actions.refresh'))
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->iconButton()
                    ->requiresConfirmation()
                    ->modalDescription(__('stocktaking.confirm.refresh'))
                    ->action(function (StocktakeItem $record): void {
                        $this->attempt(fn () => $this->service()->refreshBook($this->stocktake(), $this->user(), $record->id));
                        $this->forgetStocktake();
                        $this->ordersChanged = null;
                    }),
            ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')
                ->label(__('stocktaking.actions.back'))
                ->color('gray')
                ->url(fn (): string => static::getResource()::getUrl('view', ['record' => $this->stocktake()])),
        ];
    }
}
