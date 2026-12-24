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
 *
 * IV-06: the browser can call every public method of a page and receives what it returns, so helpers are protected
 * (the Blade views of a component reach them) and only real actions are public.
 */
abstract class StocktakePage extends Page
{
    use InteractsWithRecord;
    use RunsStocktakeAction;

    protected static string $resource = StocktakeResource::class;

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);

        abort_unless($this->service()->may($this->user(), 'view'), 403);
    }

    /** Livewire reads the record again for every request. */
    protected function stocktake(): Stocktake
    {
        /** @var Stocktake $record */
        $record = $this->getRecord();

        return $record;
    }

    /** After an operation that changed the document. */
    protected function forgetStocktake(): void
    {
        $this->stocktake()->refresh();
    }

    public function getTitle(): string|Htmlable
    {
        return __('stocktaking.singular').' '.$this->stocktake()->number;
    }
}
