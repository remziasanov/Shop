<?php

declare(strict_types=1);

namespace App\Filament\Resources\Stocktakes\Pages;

use App\Enums\StocktakeStatus;
use App\Models\StocktakeItem;
use App\Services\Warehouse\StocktakeReport;
use App\Support\Money;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * IV-08: the discrepancy report.
 */
class StocktakeDiscrepancies extends StocktakePage implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.resources.stocktakes.report';

    public string $tab = StocktakeReport::TAB_DIFFERENCE;

    /** @var array<int, int>|null */
    private ?array $movements = null;

    /** @var array<int, true>|null */
    private ?array $ordersChanged = null;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        abort_unless($this->service()->mayReadBook($this->user(), $this->stocktake()), 403);
    }

    public function booted(): void
    {
        // IV-06: a later request of an open blind count must not show the book figures either.
        if ($this->record !== null) {
            abort_unless($this->service()->mayReadBook($this->user(), $this->stocktake()), 403);
        }
    }

    public function showTab(string $tab): void
    {
        $this->tab = in_array($tab, StocktakeReport::TABS, true) ? $tab : StocktakeReport::TAB_DIFFERENCE;
        $this->resetPage($this->getTablePaginationPageName());
    }

    /**
     * @return array<string, int>
     */
    protected function totals(): array
    {
        return app(StocktakeReport::class)->totals($this->stocktake());
    }

    /**
     * «Движение после снимка» of the rows of the page, one query.
     */
    protected function movementAfter(StocktakeItem $item): int
    {
        if ($this->movements === null) {
            $records = $this->getTableRecords();
            $ids = collect($records instanceof Paginator ? $records->items() : $records)->map(fn (StocktakeItem $row): int => $row->id)->all();
            $this->movements = app(StocktakeReport::class)->movementsAfter($this->stocktake(), $ids);
        }

        return $this->movements[$item->id] ?? 0;
    }

    protected function ordersChanged(StocktakeItem $item): bool
    {
        if ($this->ordersChanged === null) {
            $records = $this->getTableRecords();
            $this->ordersChanged = app(StocktakeReport::class)->ordersChangedOf($this->stocktake(), $records instanceof Paginator ? $records->items() : $records);
        }

        return isset($this->ordersChanged[$item->id]);
    }

    public function table(Table $table): Table
    {
        $report = app(StocktakeReport::class);
        $isIssues = fn (): bool => $this->tab === StocktakeReport::TAB_ISSUES;
        $isOpen = fn (): bool => ! $isIssues() && $this->stocktake()->status !== StocktakeStatus::Posted;

        return $table
            ->query(fn (): Builder => $report->withCost($report->query($this->stocktake(), $this->tab)))
            ->columns([
                TextColumn::make('name')
                    ->label(__('stocktaking.fields.product'))
                    ->description(fn (StocktakeItem $record): string => implode(' · ', array_filter([
                        $record->sku, $record->variant_label,
                        $report->isGone($this->stocktake(), $record) ? __('stocktaking.report.gone') : null,
                        $this->ordersChanged($record) ? __('stocktaking.orders_changed.row') : null,
                    ])))
                    ->wrap(),
                TextColumn::make('issue')->label(__('stocktaking.file.issue'))->badge()->color('warning')->visible($isIssues)
                    ->formatStateUsing(fn (string $state): string => __('stocktaking.issues.'.$state)),
                TextColumn::make('book_qty')->label(__('stocktaking.fields.book'))->alignEnd()->visible(fn (): bool => ! $isIssues())->visibleFrom('md'),
                TextColumn::make('in_orders_qty')->label(__('stocktaking.fields.in_orders'))->alignEnd()->visible(fn (): bool => ! $isIssues())->visibleFrom('md'),
                TextColumn::make('expected')->label(__('stocktaking.fields.expected'))->alignEnd()->placeholder('—')
                    ->state(fn (StocktakeItem $record): ?int => $report->expected($record)),
                TextColumn::make('counted_qty')->label(__('stocktaking.fields.fact'))->alignEnd()->placeholder('—'),
                TextColumn::make('difference')->label(__('stocktaking.fields.difference'))->alignEnd()->placeholder('—')->visible(fn (): bool => ! $isIssues())
                    ->state(fn (StocktakeItem $record): ?string => ($d = $report->difference($this->stocktake(), $record)) === null ? null : sprintf('%+d', $d))
                    ->color(function (StocktakeItem $record) use ($report): ?string {
                        $difference = $report->difference($this->stocktake(), $record);

                        return match (true) {
                            $difference === null || $difference === 0 => null,
                            $difference < 0 => 'danger',
                            default => 'success',
                        };
                    }),
                TextColumn::make('movement')->label(__('stocktaking.fields.movement'))->alignEnd()->visible($isOpen)
                    ->state(fn (StocktakeItem $record): int => $this->movementAfter($record))
                    ->badge()
                    ->color(fn (int $state): string => $state === 0 ? 'gray' : 'warning'),
                TextColumn::make('amount')->label(__('stocktaking.fields.amount'))->alignEnd()->placeholder('—')->visible(fn (): bool => ! $isIssues())->visibleFrom('lg')
                    ->state(function (StocktakeItem $record) use ($report): ?string {
                        $difference = $report->difference($this->stocktake(), $record);
                        $cost = $report->cost($record);

                        return $difference === null || $cost === null ? null : Money::format($difference * $cost);
                    }),
            ])
            ->defaultSort('id')
            ->recordClasses(fn (StocktakeItem $record): ?string => $this->ordersChanged($record) ? 'fi-color-warning' : null)
            ->filters([
                Filter::make('orders_changed')
                    ->label(__('stocktaking.filters.orders_changed'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereIn('stocktake_items.id', app(StocktakeReport::class)
                        ->ordersChanged($this->stocktake())->select('stocktake_items.id'))),
            ])
            ->defaultPaginationPageOption(25)
            ->paginationPageOptions([10, 25, 50, 100])
            ->recordActions([
                Action::make('refresh')
                    ->label(__('stocktaking.actions.refresh'))
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->iconButton()
                    ->requiresConfirmation()
                    ->modalDescription(__('stocktaking.confirm.refresh'))
                    ->visible(fn (StocktakeItem $record): bool => $record->book_qty !== null
                        && $this->stocktake()->status === StocktakeStatus::Draft && $this->service()->may($this->user(), 'update'))
                    ->action(function (StocktakeItem $record): void {
                        $this->attempt(fn () => $this->service()->refreshBook($this->stocktake(), $this->user(), $record->id));
                        $this->movements = null;
                        $this->ordersChanged = null;
                        $this->forgetStocktake();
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
