<?php

declare(strict_types=1);

namespace App\Filament\Resources\OrderReturns\Pages;

use App\Filament\Resources\OrderReturns\Actions\ReturnActions;
use App\Filament\Resources\OrderReturns\OrderReturnResource;
use App\Filament\Resources\OrderReturns\Schemas\OrderReturnForm;
use App\Models\OrderReturn;
use App\Models\User;
use App\Services\Returns\ReturnService;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

/**
 * The draft form. The version the person saw travels with the form and is checked by the service.
 */
class EditOrderReturn extends EditRecord
{
    protected static string $resource = OrderReturnResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var OrderReturn $record */
        $record = $this->getRecord();

        return OrderReturnForm::state($record->order, $record);
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var OrderReturn $record */
        return ReturnActions::run(fn (ReturnService $service, User $user): OrderReturn => $service->update(
            $record->id, $data, (int) ($data['version'] ?? 0), $user,
        ));
    }

    protected function getHeaderActions(): array
    {
        return [ReturnActions::delete()];
    }

    protected function getRedirectUrl(): string
    {
        return OrderReturnResource::getUrl('view', ['record' => $this->getRecord()]);
    }
}
