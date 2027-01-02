<?php

declare(strict_types=1);

namespace App\Filament\Resources\OptionTypes\Pages;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\OptionTypes\OptionTypeResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListOptionTypes extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = OptionTypeResource::class;

    public static function helpPageId(): string
    {
        return 'list_option_types';
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
