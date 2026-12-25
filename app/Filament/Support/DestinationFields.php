<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Services\Delivery\Destination;
use App\Services\Delivery\Regions;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;

/** «Регион», «Город», «Индекс» of the order editor and the manual order form (DL-13). */
final class DestinationFields
{
    /**
     * @param  Closure  $visible  whether a zones method is chosen
     * @return list<Select|TextInput>
     */
    public static function make(Closure $visible): array
    {
        return [
            Select::make('delivery_region')
                ->label(__('delivery.checkout.region'))
                ->options(fn (): array => Regions::options())
                ->searchable()
                ->native(false)
                ->live()
                ->visible($visible),
            TextInput::make('delivery_city')->label(__('delivery.checkout.city'))->maxLength(Destination::MAX_CITY)->live(onBlur: true)->visible($visible),
            TextInput::make('delivery_postal')->label(__('delivery.checkout.postal'))->maxLength(6)->visible($visible),
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public static function destination(array $state): ?Destination
    {
        return Destination::make($state['delivery_region'] ?? null, $state['delivery_city'] ?? null, $state['delivery_postal'] ?? null);
    }
}
