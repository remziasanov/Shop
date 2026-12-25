<?php

declare(strict_types=1);

namespace App\Filament\Resources\Mailings\Pages;

use App\Filament\Resources\Mailings\MailingResource;
use App\Filament\Resources\Mailings\Support\MailingActions;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewMailing extends ViewRecord
{
    protected static string $resource = MailingResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
            MailingActions::preview(),
            MailingActions::test(),
            MailingActions::start(),
            MailingActions::pause(),
            MailingActions::resume(),
            MailingActions::cancel(),
            MailingActions::copy(),
            MailingActions::delete(),
        ];
    }
}
