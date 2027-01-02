<?php

declare(strict_types=1);

namespace App\Filament\Resources\Collections\Pages;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\Collections\CollectionResource;
use App\Models\Collection;
use App\Services\Access\CatalogAccess;
use App\Services\Collections\CollectionCounts;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Pagination\Paginator;

class ListCollections extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = CollectionResource::class;

    public static function helpPageId(): string
    {
        return 'list_collections';
    }

    /** @var array<int, int>|null */
    private ?array $guestCounts = null;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }

    /**
     * CL-08: the guest numbers of every row of the page, computed together.
     */
    public function guestCount(Collection $record): int
    {
        if (! isset($this->guestCounts[$record->id])) {
            $records = $this->getTableRecords();
            $this->guestCounts = app(CollectionCounts::class)->for($records instanceof Paginator ? $records->items() : $records, app(CatalogAccess::class)->guest());
        }

        return $this->guestCounts[$record->id] ?? 0;
    }
}
