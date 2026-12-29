<?php

declare(strict_types=1);

namespace App\Filament\Resources\Exchange\ExchangeSources\Pages;

use App\Filament\Resources\Exchange\ExchangeRuns\ExchangeRunResource;
use App\Filament\Resources\Exchange\ExchangeSources\ExchangeSourceResource;
use App\Services\Integrations\Exchange\ExchangeFeatures;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListExchangeSources extends ListRecords
{
    protected static string $resource = ExchangeSourceResource::class;

    public function getSubheading(): ?string
    {
        return app(ExchangeFeatures::class)->importEnabled() ? null : __('integrations.exchange.off_hint');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('journal')
                ->label(__('integrations.exchange.journal.title'))
                ->icon(Heroicon::OutlinedClipboardDocumentList)
                ->color('gray')
                ->url(ExchangeRunResource::getUrl()),
            CreateAction::make(),
        ];
    }
}
