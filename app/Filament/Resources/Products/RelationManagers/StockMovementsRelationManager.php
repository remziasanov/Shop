<?php

declare(strict_types=1);

namespace App\Filament\Resources\Products\RelationManagers;

use App\Filament\Resources\StockMovements\Actions\ExportMovementsAction;
use App\Filament\Resources\StockMovements\Concerns\HasMovementParams;
use App\Filament\Resources\StockMovements\Tables\StockMovementsTable;
use App\Models\Product;
use App\Models\StockMovement;
use App\Services\Stock\StockMovementQuery;
use App\Services\Stock\StockMovementSummary;
use App\Settings\WarehouseSettings;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Url;

/**
 * The «Движение остатка» tab of a product card (SJ-12, SJ-14): the history of the card and of its variants, the sums of
 * the last 30 days and the export (SJ-15).
 */
class StockMovementsRelationManager extends RelationManager
{
    use HasMovementParams;

    protected static string $relationship = 'stockMovements';

    /** «История» of a variant row opens the tab with this variant chosen. */
    #[Url(as: 'history_variant')]
    public ?int $historyVariant = null;

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('stock_journal.tab');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return app(WarehouseSettings::class)->journal_enabled && Gate::allows('viewAny', StockMovement::class);
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return StockMovementsTable::configure($table, withProduct: false)
            ->modifyQueryUsing(function (Builder $query): Builder {
                /** @var Builder<StockMovement> $query */
                return StockMovementQuery::apply(StockMovementsTable::eagerLoad($query, false), $this->movementParams());
            })
            ->description(fn (): string => $this->summary())
            ->filters([
                SelectFilter::make('variant_id')
                    ->label(__('stock_journal.filters.variant'))
                    ->options(fn (): array => $this->variantOptions())
                    ->default(fn (): ?int => $this->historyVariant)
                    ->visible(fn (): bool => $this->product()->has_variants)
                    ->query(fn (Builder $query): Builder => $query),
            ])
            ->headerActions([
                ExportMovementsAction::make(fn (): array => ['product_id' => $this->product()->id] + $this->movementParams()),
            ])
            ->emptyStateHeading(__('stock_journal.table.empty'));
    }

    private function summary(): string
    {
        $variant = $this->tableFilters['variant_id']['value'] ?? null;
        $sums = app(StockMovementSummary::class)->forProduct($this->product()->id, filled($variant) ? (int) $variant : null);
        $signed = fn (int $value): string => $value > 0 ? '+'.$value : ($value < 0 ? '−'.abs($value) : '0');

        return __('stock_journal.summary', [
            'days' => StockMovementSummary::DAYS,
            'incoming' => $signed($sums['incoming']),
            'outgoing' => $signed($sums['outgoing']),
            'corrections' => $signed($sums['corrections']),
        ]);
    }

    /**
     * «ART — red, M», one query.
     *
     * @return array<int, string>
     */
    private function variantOptions(): array
    {
        $rows = DB::table('product_variants as v')
            ->leftJoin('product_variant_values as pvv', 'pvv.variant_id', '=', 'v.id')
            ->leftJoin('option_values as ov', 'ov.id', '=', 'pvv.option_value_id')
            ->where('v.product_id', $this->product()->id)
            ->orderBy('v.sort_order')->orderBy('v.id')->orderBy('pvv.option_type_id')
            ->get(['v.id', 'v.sku', 'ov.value']);

        $options = [];

        foreach ($rows->groupBy('id') as $id => $group) {
            $values = $group->pluck('value')->filter()->implode(', ');
            $options[(int) $id] = $group->first()->sku.($values === '' ? '' : ' — '.$values);
        }

        return $options;
    }

    private function product(): Product
    {
        /** @var Product $owner */
        $owner = $this->getOwnerRecord();

        return $owner;
    }
}
