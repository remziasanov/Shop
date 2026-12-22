<?php

declare(strict_types=1);

namespace App\Filament\Resources\SearchMisses\Pages;

use App\Filament\Resources\SearchMisses\SearchMissResource;
use App\Models\SearchMiss;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListSearchMisses extends ListRecords
{
    protected static string $resource = SearchMissResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('clear')
                ->label(__('search_admin.misses.actions.clear'))
                ->color('danger')
                ->requiresConfirmation()
                ->modalDescription(__('search_admin.misses.actions.clear_confirm'))
                ->authorize(fn (): bool => SearchMissResource::canDeleteAny())
                ->action(function (): void {
                    SearchMiss::query()->delete();

                    Notification::make()->success()->title(__('search_admin.misses.cleared'))->send();
                }),
        ];
    }
}
