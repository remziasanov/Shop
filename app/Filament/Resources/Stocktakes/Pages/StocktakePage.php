<?php

declare(strict_types=1);

namespace App\Filament\Resources\Stocktakes\Pages;

use App\Filament\Resources\Stocktakes\StocktakeResource;
use App\Filament\Resources\Stocktakes\Support\RunsStocktakeAction;
use App\Models\Stocktake;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Base of the pages of one stocktake: the record is read again for every request, so its state is current.
 */
abstract class StocktakePage extends Page
{
    use InteractsWithRecord;
    use RunsStocktakeAction;

    protected static string $resource = StocktakeResource::class;

    private ?Stocktake $stocktake = null;

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);

        abort_unless($this->service()->may($this->user(), 'view'), 403);
    }

    public function stocktake(): Stocktake
    {
        /** @var Stocktake $record */
        $record = $this->getRecord();

        return $this->stocktake ??= Stocktake::query()->findOrFail($record->getKey());
    }

    protected function forgetStocktake(): void
    {
        $this->stocktake = null;
    }

    public function getTitle(): string|Htmlable
    {
        return __('stocktaking.singular').' '.$this->stocktake()->number;
    }
}
