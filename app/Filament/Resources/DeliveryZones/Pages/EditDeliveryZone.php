<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryZones\Pages;

use App\Exceptions\DeliveryZoneException;
use App\Filament\Resources\DeliveryZones\Actions\ZoneActions;
use App\Filament\Resources\DeliveryZones\DeliveryZoneResource;
use App\Models\DeliveryZone;
use App\Services\Delivery\Measure;
use App\Services\Delivery\ZoneSaver;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;

class EditDeliveryZone extends EditRecord
{
    protected static string $resource = DeliveryZoneResource::class;

    protected function getHeaderActions(): array
    {
        return [ZoneActions::delete()->successRedirectUrl(DeliveryZoneResource::getUrl())];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var DeliveryZone $zone */
        $zone = $this->getRecord();

        $data['places'] = $zone->places()->orderBy('id')->get()->map(fn ($place): array => [
            'type' => $place->type->value,
            'region_code' => $place->region_code === '' ? null : $place->region_code,
            'value' => $place->value,
        ])->all();
        $data['rates'] = $zone->rates()->orderBy('id')->get()->map(fn ($rate): array => [
            'method_code' => $rate->method_code,
            'weight_to' => Measure::kgFromGrams($rate->weight_to_g),
            'price' => $rate->price,
            'days_min' => $rate->days_min,
            'days_max' => $rate->days_max,
            'extra_per_kg' => $rate->extra_per_kg,
        ])->all();

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var DeliveryZone $record */
        try {
            return app(ZoneSaver::class)->save($record, $data, ZoneActions::actor());
        } catch (DeliveryZoneException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            throw new Halt;
        }
    }
}
