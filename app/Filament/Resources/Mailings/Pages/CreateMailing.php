<?php

declare(strict_types=1);

namespace App\Filament\Resources\Mailings\Pages;

use App\Filament\Resources\Mailings\MailingResource;
use App\Filament\Resources\Mailings\Support\MailingActions;
use App\Filament\Resources\Mailings\Support\SavesMailing;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateMailing extends CreateRecord
{
    use SavesMailing;

    protected static string $resource = MailingResource::class;

    protected function getHeaderActions(): array
    {
        return [MailingActions::preview()];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        return $this->saveMailing(null, $data);
    }
}
