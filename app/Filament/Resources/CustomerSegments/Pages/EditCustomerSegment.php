<?php

declare(strict_types=1);

namespace App\Filament\Resources\CustomerSegments\Pages;

use App\Exceptions\SegmentException;
use App\Filament\Resources\CustomerSegments\CustomerSegmentResource;
use App\Filament\Resources\CustomerSegments\Support\PreviewsSegment;
use App\Filament\Resources\CustomerSegments\Support\SegmentActions;
use App\Filament\Resources\CustomerSegments\Support\SegmentFormData;
use App\Models\CustomerSegment;
use App\Models\User;
use App\Services\Segments\SegmentService;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;

class EditCustomerSegment extends EditRecord
{
    use PreviewsSegment;

    protected static string $resource = CustomerSegmentResource::class;

    protected function getHeaderActions(): array
    {
        return [ViewAction::make(), SegmentActions::delete()];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['conditions'] = SegmentFormData::toForm((array) ($data['conditions'] ?? []));

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var CustomerSegment $record */
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        try {
            return app(SegmentService::class)->save($actor, $record, ['conditions' => SegmentFormData::toStored((array) ($data['conditions'] ?? []))] + $data);
        } catch (SegmentException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            throw new Halt;
        }
    }
}
