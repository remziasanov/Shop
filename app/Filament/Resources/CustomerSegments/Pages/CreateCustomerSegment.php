<?php

declare(strict_types=1);

namespace App\Filament\Resources\CustomerSegments\Pages;

use App\Exceptions\SegmentException;
use App\Filament\Resources\CustomerSegments\CustomerSegmentResource;
use App\Filament\Resources\CustomerSegments\Support\PreviewsSegment;
use App\Filament\Resources\CustomerSegments\Support\SegmentFormData;
use App\Models\User;
use App\Services\Segments\SegmentService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;

class CreateCustomerSegment extends CreateRecord
{
    use PreviewsSegment;

    protected static string $resource = CustomerSegmentResource::class;

    protected static bool $canCreateAnother = false;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        try {
            return app(SegmentService::class)->save($actor, null, ['conditions' => SegmentFormData::toStored((array) ($data['conditions'] ?? []))] + $data);
        } catch (SegmentException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            throw new Halt;
        }
    }
}
