<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Enums\CheckoutChoice;
use App\Enums\DeliveryKind;
use App\Services\Cart\CartSummary;
use App\Services\Sales\DeliveryOption;
use App\Support\Money;

/**
 * What the checkout shows for every delivery method once a zones method is offered (DZ-03, DZ-08): the price and term for
 * the chosen address. OrderService prices the chosen method again from locked rows; nothing here is trusted later.
 */
final class CheckoutQuotes
{
    public function __construct(
        private readonly DeliveryPricing $pricing,
        private readonly ParcelEstimator $parcels,
        private readonly DeliveryFeatures $features,
    ) {}

    /**
     * Whether the checkout asks for a region and a city.
     *
     * @param  list<DeliveryOption>  $options
     */
    public function needsDestination(array $options): bool
    {
        foreach ($options as $option) {
            if ($option->kind !== DeliveryKind::Fixed) {
                return true;
            }
        }

        return false;
    }

    /**
     * The parcel of the order part of the cart; null while weight and dimensions are off.
     */
    public function parcel(CartSummary $summary): ?Parcel
    {
        if (! $this->features->dimensions()) {
            return null;
        }

        $lines = [];

        foreach ($summary->lines as $line) {
            if (! $line->unavailable && $line->target !== CheckoutChoice::Reservation) {
                $lines[] = ['product' => $line->product, 'variant' => $line->variant, 'qty' => $line->qty];
            }
        }

        return $this->parcels->estimate($lines);
    }

    /**
     * The methods that can be listed, in the order of the settings.
     *
     * @return array<string, array{method: DeliveryOption, quote: DeliveryPrice, label: string, term: string|null}> by method code
     */
    public function rows(CartSummary $summary, ?Destination $destination, bool $freeDelivery): array
    {
        $parcel = $this->parcel($summary);
        $rows = [];

        foreach ($summary->deliveryOptions as $entry) {
            $method = $entry['method'];
            $quote = $this->pricing->price($method, $destination, $parcel, $summary->itemsTotal);

            if ($quote->unavailable?->hidesMethod()) {
                continue;
            }

            if ($freeDelivery && $quote->known()) {
                $quote = $quote->free();
            }

            $rows[$method->key] = [
                'method' => $method,
                'quote' => $quote,
                'label' => $this->label($quote),
                'term' => DeliveryTerm::format($quote->daysMin, $quote->daysMax),
            ];
        }

        return $rows;
    }

    /** «450 ₽», «Бесплатно», «Рассчитает менеджер», «—» (the address is missing) or the reason. */
    public function label(DeliveryPrice $quote): string
    {
        return match (true) {
            $quote->unavailable !== null => $quote->unavailable->message(),
            $quote->needsDestination => __('delivery.checkout.choose_address'),
            $quote->isManager() => __('delivery.checkout.manager_price'),
            $quote->price === 0 => __('storefront_sales.checkout.free'),
            default => Money::format($quote->price),
        };
    }
}
