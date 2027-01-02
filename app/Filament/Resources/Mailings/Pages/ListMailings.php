<?php

declare(strict_types=1);

namespace App\Filament\Resources\Mailings\Pages;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\Mailings\MailingResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListMailings extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = MailingResource::class;

    public static function helpPageId(): string
    {
        return 'list_mailings';
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
