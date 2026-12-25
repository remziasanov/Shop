<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryZones\Pages;

use App\Exceptions\DeliveryZoneException;
use App\Filament\Resources\DeliveryZones\Actions\ZoneActions;
use App\Filament\Resources\DeliveryZones\DeliveryZoneResource;
use App\Services\Delivery\ZoneSaver;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;

class CreateDeliveryZone extends CreateRecord
{
    protected static string $resource = DeliveryZoneResource::class;

    protected static bool $canCreateAnother = false;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(ZoneSaver::class)->save(null, $data, ZoneActions::actor());
        } catch (DeliveryZoneException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            throw new Halt;
        }
    }
}
