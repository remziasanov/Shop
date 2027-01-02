<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Enums\CarrierCode;
use App\Enums\CarrierService;
use App\Enums\HintKind;
use App\Enums\HintPlace;
use App\Models\PickupPoint;
use App\Services\Delivery\Destination;
use App\Services\Delivery\Hints\AddressHints;
use App\Services\Delivery\PickupPointSearch;
use App\Services\Delivery\Regions;
use App\Services\Sales\DeliveryOption;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;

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
                ->label(__('delivery.checkout.region'))->helperText(__('delivery.hints.destination_region'))
                ->options(fn (): array => Regions::options())
                ->searchable()
                ->native(false)
                ->live()
                ->visible($visible),
            self::city($visible),
            TextInput::make('delivery_postal')->label(__('delivery.checkout.postal'))->helperText(__('delivery.hints.destination_postal'))->maxLength(6)->visible($visible),
        ];
    }

    /** The city field; with hints in the admin on it suggests city names as the staff member types (AH-06). */
    private static function city(Closure $visible): TextInput
    {
        $field = TextInput::make('delivery_city')->label(__('delivery.checkout.city'))->maxLength(Destination::MAX_CITY)->visible($visible);

        if (! app(AddressHints::class)->shownAt(HintPlace::Admin)) {
            return $field->live(onBlur: true);
        }

        return $field->live(debounce: 600)->datalist(fn (Get $get): array => array_values(array_unique(array_filter(array_column(
            app(AddressHints::class)->suggest(HintKind::City, (string) $get('delivery_city'), $get('delivery_region')), 'city',
        )))));
    }

    /**
     * DL-13: the pickup point of a pickup method, searched in the shop copy.
     *
     * @param  Closure(mixed): ?DeliveryOption  $option  the chosen method from the value of the method field
     */
    public static function pickup(Closure $option): Select
    {
        $service = function (Get $get) use ($option): ?CarrierCode {
            $rule = $option($get('delivery_method'))?->carrier;

            return $rule !== null && $rule->service === CarrierService::Pickup ? $rule->carrier : null;
        };
        $label = fn (PickupPoint $point): string => $point->address.' — '.$point->name;
        $options = function (Get $get, string $search) use ($service, $label): array {
            $carrier = $service($get);
            $destination = self::destination(['delivery_region' => $get('delivery_region'), 'delivery_city' => $get('delivery_city'), 'delivery_postal' => $get('delivery_postal')]);

            if ($carrier === null || $destination === null) {
                return [];
            }

            return app(PickupPointSearch::class)->list($carrier, $destination, $search, 50)['points']
                ->mapWithKeys(fn (PickupPoint $point): array => [$point->id => $label($point)])->all();
        };

        return Select::make('delivery_pickup')
            ->label(__('delivery.editor.pickup_point'))->helperText(__('delivery.hints.destination_pickup'))
            ->searchable()
            ->native(false)
            ->options(fn (Get $get): array => $options($get, ''))
            ->getSearchResultsUsing(fn (Get $get, string $search): array => $options($get, $search))
            ->getOptionLabelUsing(function (mixed $value) use ($label): ?string {
                $point = is_numeric($value) ? PickupPoint::query()->find((int) $value) : null;

                return $point === null ? null : $label($point);
            })
            ->visible(fn (Get $get): bool => $service($get) !== null)
            ->columnSpanFull();
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public static function destination(array $state): ?Destination
    {
        return Destination::make($state['delivery_region'] ?? null, $state['delivery_city'] ?? null, $state['delivery_postal'] ?? null);
    }
}
