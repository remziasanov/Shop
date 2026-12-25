<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Enums\CarrierAnswerStatus;
use App\Enums\CarrierCode;
use App\Enums\CarrierService;
use App\Enums\DeliveryPriceSource;
use App\Enums\DeliveryUnavailable;
use App\Enums\QuoteMode;
use App\Services\Delivery\Carriers\CarrierManager;
use App\Services\Delivery\Carriers\Data\CarrierQuote;
use App\Services\Sales\DeliveryOption;
use App\Settings\DeliverySettings;

/**
 * The price of a carrier method (DL-07…DL-11): the cheapest allowed tariff of the kind of the row with its price rules,
 * else the last known answer, else the fallback price of the row, else «the manager will price it». A failing service
 * never removes a method; a refusal does.
 */
final class CarrierPricing
{
    public function __construct(
        private readonly CarrierQuotes $quotes,
        private readonly CarrierManager $carriers,
        private readonly DeliveryOffers $offers,
        private readonly DeliveryFeatures $features,
        private readonly DeliverySettings $settings,
    ) {}

    /**
     * The answers for every service of these methods, asked at once (DL-08).
     *
     * @param  list<DeliveryOption>  $options
     * @return array<string, CarrierAnswer>
     */
    public function prefetch(array $options, ?Destination $destination, ?Parcel $parcel, int $itemsTotal, int $cartId, QuoteMode $mode): array
    {
        if ($destination === null || $parcel === null) {
            return [];
        }

        $needed = [];

        foreach ($options as $option) {
            $rule = $option->carrier;

            if ($rule === null || ! $this->features->carrier($rule->carrier) || ($rule->service === CarrierService::Post && $destination->postalCode === null)) {
                continue;
            }

            // A degraded price shown a moment ago is not asked for again.
            if ($this->reusable($option, $destination, $parcel, $itemsTotal, $cartId, $mode) === null) {
                $needed[$rule->carrier->value] = $rule->carrier;
            }
        }

        return $needed === [] ? [] : $this->quotes->for(array_values($needed), $destination, $parcel, $itemsTotal, $mode);
    }

    /**
     * @param  array<string, CarrierAnswer>  $answers  of {@see prefetch()}
     */
    public function price(DeliveryOption $option, Destination $destination, ?Parcel $parcel, int $itemsTotal, ?int $cartId, QuoteMode $mode, array $answers = []): DeliveryPrice
    {
        $rule = $option->carrier;

        if ($rule === null || $parcel === null || ! $this->features->carrier($rule->carrier)) {
            return DeliveryPrice::unavailable(DeliveryUnavailable::Disabled);
        }

        if ($rule->service === CarrierService::Post && $destination->postalCode === null) {
            return DeliveryPrice::unavailable(DeliveryUnavailable::NeedsPostal);
        }

        if ($cartId !== null && ($offer = $this->reusable($option, $destination, $parcel, $itemsTotal, $cartId, $mode)) !== null) {
            return $offer;
        }

        $answer = $answers[$rule->carrier->value]
            ?? $this->quotes->for([$rule->carrier], $destination, $parcel, $itemsTotal, $mode)[$rule->carrier->value];

        if ($answer->status === CarrierAnswerStatus::NotAsked) {
            return DeliveryPrice::pending($rule->carrier, $rule->service);
        }

        $price = $this->priced($rule, $answer);

        if ($cartId !== null && $mode === QuoteMode::Storefront && $price->known()) {
            $this->offers->put($cartId, $option->key, $this->fingerprint($rule, $destination, $parcel, $itemsTotal), $price);
        }

        return $price;
    }

    /** The stored offer that may stand in for a new calculation. */
    private function reusable(DeliveryOption $option, Destination $destination, Parcel $parcel, int $itemsTotal, int $cartId, QuoteMode $mode): ?DeliveryPrice
    {
        $rule = $option->carrier;

        if ($rule === null || $mode === QuoteMode::Staff) {
            return null;
        }

        $offer = $this->offers->get($cartId, $option->key, $this->fingerprint($rule, $destination, $parcel, $itemsTotal));

        if ($offer === null) {
            return null;
        }

        // A submit takes what was shown; the page takes a fallback again for two minutes, a fresh price from the cache.
        return ! $mode->mayRequest() || ($offer['price']->source !== DeliveryPriceSource::Carrier && $offer['age'] < DeliveryOffers::DEGRADED_REUSE_SECONDS)
            ? $offer['price']
            : null;
    }

    private function priced(CarrierRule $rule, CarrierAnswer $answer): DeliveryPrice
    {
        if ($answer->status === CarrierAnswerStatus::TooHeavy) {
            return DeliveryPrice::unavailable(DeliveryUnavailable::TooHeavy);
        }

        if ($answer->status === CarrierAnswerStatus::NoPlace) {
            return DeliveryPrice::unavailable(DeliveryUnavailable::NeedsPostal);
        }

        if ($answer->status === CarrierAnswerStatus::Refusal) {
            return DeliveryPrice::unavailable(DeliveryUnavailable::NotServed);
        }

        if ($answer->status === CarrierAnswerStatus::Failed) {
            return $this->fallback($rule, $answer->carrierCityCode);
        }

        $quote = $this->cheapest($rule->carrier, $rule->service, $answer->quotes);

        if ($quote === null) {
            return DeliveryPrice::unavailable(DeliveryUnavailable::NotServed);
        }

        $price = $rule->apply($quote->price);
        $handling = max(0, $this->settings->handling_days);
        $days = fn (?int $value): ?int => $value === null ? null : $value + $handling;

        return DeliveryPrice::carrier(
            $rule->carrier,
            $rule->service,
            $price,
            $answer->status === CarrierAnswerStatus::Stale ? DeliveryPriceSource::CarrierCached : DeliveryPriceSource::Carrier,
            $price,
            $days($quote->daysMin),
            $days($quote->daysMax),
            $quote->tariffCode,
            mb_substr($quote->tariffName, 0, 150),
            $quote->price,
            $answer->carrierCityCode,
        );
    }

    /** DL-09: the rules of DL-07 are not applied to the fallback price. */
    private function fallback(CarrierRule $rule, ?string $cityCode): DeliveryPrice
    {
        $source = $rule->fallbackPrice === null ? DeliveryPriceSource::Manager : DeliveryPriceSource::Fallback;

        return DeliveryPrice::carrier(
            $rule->carrier,
            $rule->service,
            $rule->fallbackPrice ?? 0,
            $source,
            $rule->fallbackPrice,
            carrierCityCode: $cityCode,
            termText: $rule->fallbackPrice === null ? null : $rule->fallbackTerm,
        );
    }

    /**
     * @param  list<CarrierQuote>  $quotes
     */
    private function cheapest(CarrierCode $carrier, CarrierService $service, array $quotes): ?CarrierQuote
    {
        $tariffs = $this->carriers->config($carrier)->tariffs;
        $best = null;

        foreach ($quotes as $quote) {
            if ($quote->service === $service && ($tariffs === [] || in_array($quote->tariffCode, $tariffs, true)) && ($best === null || $quote->price < $best->price)) {
                $best = $quote;
            }
        }

        return $best;
    }

    /** Everything that can change the price; a new cart, address or setting makes the stored offer stale. */
    private function fingerprint(CarrierRule $rule, Destination $destination, Parcel $parcel, int $itemsTotal): string
    {
        return sha1((string) json_encode([
            $rule, $destination->regionCode, $destination->cityKey, $destination->postalCode,
            $parcel->weightG, $parcel->lengthMm, $parcel->widthMm, $parcel->heightMm, $itemsTotal,
            $this->settings->handling_days, $this->carriers->fingerprint($rule->carrier), $this->carriers->config($rule->carrier)->tariffs,
        ]));
    }
}
