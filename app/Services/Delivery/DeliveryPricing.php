<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Enums\DeliveryKind;
use App\Enums\DeliveryPriceSource;
use App\Enums\DeliveryUnavailable;
use App\Enums\QuoteMode;
use App\Enums\ZoneMiss;
use App\Services\Sales\DeliveryOption;

/**
 * The one place that prices a delivery method (DZ-02): fixed rows by {@see DeliveryOption::priceFor()}, zones rows by the
 * zone of the destination and the tariff for the weight of the parcel (DZ-04…DZ-07), carrier rows by the answer of the
 * service ({@see CarrierPricing}, DL-07…DL-11). Nothing here comes from a client.
 *
 * @phpstan-import-type ZoneRate from ZoneCatalog
 */
final class DeliveryPricing
{
    public function __construct(
        private readonly ZoneMatcher $zones,
        private readonly DeliveryFeatures $features,
        private readonly CarrierPricing $carriers,
    ) {}

    /**
     * @param  int|null  $cartId  the cart of a buyer: a carrier price is kept for, and taken from, this cart (DL-11)
     * @param  QuoteMode  $mode  how a carrier method may reach the service
     * @param  array<string, CarrierAnswer>  $answers  answers already asked for all methods at once
     */
    public function price(DeliveryOption $option, ?Destination $destination, ?Parcel $parcel, int $itemsTotal, ?int $cartId = null, QuoteMode $mode = QuoteMode::Storefront, array $answers = []): DeliveryPrice
    {
        if ($option->kind === DeliveryKind::Fixed) {
            $price = $option->priceFor($itemsTotal);
            $source = $price === 0 && $option->price > 0 ? DeliveryPriceSource::Free : DeliveryPriceSource::Fixed;

            return DeliveryPrice::of($price, $source, $option->price);
        }

        if (! $this->features->allows($option->kind)) {
            return DeliveryPrice::unavailable(DeliveryUnavailable::Disabled);
        }

        if ($destination === null) {
            return DeliveryPrice::needsDestination();
        }

        $price = $option->kind === DeliveryKind::Carrier
            ? $this->carriers->price($option, $destination, $parcel, $itemsTotal, $cartId, $mode, $answers)
            : $this->zonePrice($option, $destination, $parcel);

        // «Бесплатно от» needs no answer of a service: a pending carrier price is free as well.
        $priced = $price->known() || $price->isPending();

        return $priced && $option->freeFrom !== null && $itemsTotal >= $option->freeFrom ? $price->free() : $price;
    }

    private function zonePrice(DeliveryOption $option, Destination $destination, ?Parcel $parcel): DeliveryPrice
    {
        $zone = $this->zones->find($destination);
        $weighted = $this->features->dimensions();
        $rates = [];

        foreach ($zone['rates'] ?? [] as $rate) {
            // DZ-05: without weights only the tariffs for any weight apply.
            if ($rate['method'] === $option->key && ($weighted || $rate['weight_to_g'] === null)) {
                $rates[] = $rate;
            }
        }

        if ($zone === null || $rates === []) {
            return $option->zoneMiss === ZoneMiss::Manager
                ? DeliveryPrice::of(0, DeliveryPriceSource::Manager, null, null, null, $zone['id'] ?? null, $zone['name'] ?? null)
                : DeliveryPrice::unavailable(DeliveryUnavailable::NotServed);
        }

        $rate = $this->rateFor($rates, $weighted && $parcel !== null ? $parcel->weightG : 0);

        if ($rate === null) {
            return DeliveryPrice::unavailable(DeliveryUnavailable::TooHeavy);
        }

        return DeliveryPrice::of($rate['price'], DeliveryPriceSource::Zone, $rate['price'], $rate['days_min'], $rate['days_max'], $zone['id'], $zone['name']);
    }

    /**
     * The tariff with the smallest bound that holds the weight, else the one for any weight, else the last bound with
     * its surcharge per started kilogram.
     *
     * @param  list<ZoneRate>  $rates
     * @return ZoneRate|null
     */
    private function rateFor(array $rates, int $weight): ?array
    {
        $bounded = array_values(array_filter($rates, fn (array $rate): bool => $rate['weight_to_g'] !== null));
        usort($bounded, fn (array $a, array $b): int => $a['weight_to_g'] <=> $b['weight_to_g']);

        foreach ($bounded as $rate) {
            if ($rate['weight_to_g'] >= $weight) {
                return $rate;
            }
        }

        foreach ($rates as $rate) {
            if ($rate['weight_to_g'] === null) {
                return $rate;
            }
        }

        $last = $bounded === [] ? null : $bounded[array_key_last($bounded)];

        if ($last === null || $last['extra_per_kg'] === null) {
            return null;
        }

        $kilograms = intdiv($weight - (int) $last['weight_to_g'] + 999, 1000);
        $last['price'] += $last['extra_per_kg'] * $kilograms;

        return $last;
    }
}
