<?php

declare(strict_types=1);

namespace App\Filament\Resources\Stocktakes\Pages;

use App\Enums\StocktakeScope;
use App\Enums\StocktakeUncounted;
use App\Filament\Resources\Stocktakes\StocktakeResource;
use App\Filament\Resources\Stocktakes\Support\RunsStocktakeAction;
use App\Services\Catalog\CategoryTree;
use App\Settings\WarehouseSettings;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Utilities\Get;

class ListStocktakes extends ListRecords
{
    use RunsStocktakeAction;

    protected static string $resource = StocktakeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('start')
                ->label(__('stocktaking.actions.start'))
                ->visible(fn (): bool => $this->service()->may($this->user(), 'create'))
                // IV-01: one open stocktake at a time.
                ->disabled(fn (): bool => $this->service()->hasOpen())
                ->tooltip(fn (): ?string => $this->service()->hasOpen() ? __('stocktaking.errors.open_exists') : null)
                ->modalSubmitActionLabel(__('stocktaking.actions.start'))
                ->schema([
                    Select::make('scope')->label(__('stocktaking.fields.scope'))
                        ->options(StocktakeScope::options())->default(StocktakeScope::All->value)->required()->live(),
                    Select::make('category_ids')->label(__('stocktaking.fields.categories'))
                        ->multiple()->required()
                        ->options(fn (): array => app(CategoryTree::class)->indentedOptions())
                        ->visible(fn (Get $get): bool => $get('scope') === StocktakeScope::Categories->value),
                    Radio::make('uncounted')->label(__('stocktaking.fields.uncounted'))
                        ->options(StocktakeUncounted::options())->default(StocktakeUncounted::Skip->value)->required(),
                    Toggle::make('include_open_orders')->label(__('stocktaking.fields.include_open_orders'))
                        ->default(fn (): bool => app(WarehouseSettings::class)->stocktaking_include_open_orders),
                    Toggle::make('hide_book_qty')->label(__('stocktaking.fields.hide_book_qty'))->default(false),
                    Textarea::make('comment')->label(__('stocktaking.fields.comment'))->maxLength(500),
                ])
                ->action(function (array $data): void {
                    $stocktake = $this->attempt(fn () => $this->service()->create($data, $this->user()));

                    if ($stocktake !== null) {
                        $this->redirect(StocktakeResource::getUrl('view', ['record' => $stocktake]));
                    }
                }),
        ];
    }
}
