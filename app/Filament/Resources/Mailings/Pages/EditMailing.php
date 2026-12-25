<?php

declare(strict_types=1);

namespace App\Filament\Resources\Mailings\Pages;

use App\Filament\Resources\Mailings\MailingResource;
use App\Filament\Resources\Mailings\Support\MailingActions;
use App\Filament\Resources\Mailings\Support\SavesMailing;
use App\Models\Mailing;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditMailing extends EditRecord
{
    use SavesMailing;

    protected static string $resource = MailingResource::class;

    protected function getHeaderActions(): array
    {
        return [ViewAction::make(), MailingActions::preview()];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var Mailing $record */
        $record = $this->getRecord();

        return ['audience' => $record->audience->value, 'promo_mode' => $record->promo_mode->value] + $data;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Mailing $record */
        $saved = $this->saveMailing($record, $data);
        $this->record = $saved;

        return $saved;
    }

    /** The version of the saved record goes back into the form, so that a second save is not refused. */
    protected function afterSave(): void
    {
        $this->data['version'] = $this->getRecord()->getAttribute('version');
    }
}
