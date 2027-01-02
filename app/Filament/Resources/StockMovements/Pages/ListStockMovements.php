<?php

declare(strict_types=1);

namespace App\Filament\Resources\StockMovements\Pages;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\StockMovements\Actions\AdjustStockAction;
use App\Filament\Resources\StockMovements\Actions\ExportMovementsAction;
use App\Filament\Resources\StockMovements\Concerns\HasMovementParams;
use App\Filament\Resources\StockMovements\StockMovementResource;
use App\Models\StockMovement;
use App\Services\Stock\StockMovementQuery;
use Filament\Resources\Pages\ListRecords;

class ListStockMovements extends ListRecords
{
    use HasMovementParams {
        movementParams as private filterParams;
    }
    use HasPageHelp;

    protected static string $resource = StockMovementResource::class;

    public static function helpPageId(): string
    {
        return 'list_stock_movements';
    }

    /**
     * SJ-01: the journal starts with the first operation after the update; the page says since when.
     */
    public function getSubheading(): ?string
    {
        $since = StockMovement::query()->orderBy('id')->value('created_at');

        return $since === null ? __('stock_journal.since_none') : __('stock_journal.since', ['date' => $since->format('d.m.Y')]);
    }

    /**
     * The global journal always has a period (SJ-13).
     *
     * @return array<string, mixed>
     */
    public function movementParams(): array
    {
        return $this->filterParams() + StockMovementQuery::period((array) (($this->tableFilters ?? [])['period'] ?? []));
    }

    protected function getHeaderActions(): array
    {
        return [
            AdjustStockAction::make(),
            ExportMovementsAction::make(fn (): array => $this->movementParams()),
        ];
    }
}
