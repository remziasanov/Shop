<?php

declare(strict_types=1);

namespace App\Livewire\Storefront;

use App\Enums\DeliveryKind;
use App\Models\CustomerAddress;
use App\Services\Cart\CartSummary;
use App\Services\Delivery\CheckoutQuotes;
use App\Services\Delivery\DeliveryPrice;
use App\Services\Delivery\Destination;
use App\Services\Delivery\Regions;
use App\Services\Sales\CheckoutMethods;
use App\Settings\DeliverySettings;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;

/**
 * The checkout of a shop that offers a zones method (DZ-03, DZ-08): {@see CheckoutForm} with a region, a city and a
 * price per method. The checkout page mounts it only then, so the plain checkout keeps its state and HTML. All pricing is
 * in {@see CheckoutQuotes}; OrderService prices the chosen method again.
 */
class CheckoutDestinationForm extends CheckoutForm
{
    /** @var array{region: mixed, city: mixed, postal: mixed} typed by the customer */
    public array $destination = ['region' => '', 'city' => '', 'postal' => ''];

    /** @var array{key: string, price: int} the delivery price the page showed last, only compared (DZ-08) */
    #[Locked]
    public array $shownDelivery = ['key' => '', 'price' => 0];

    /**
     * @return array<string, array<int, mixed>>
     */
    protected function rules(): array
    {
        $rules = parent::rules();
        $selected = app(CheckoutMethods::class)->delivery($this->delivery);
        // Required when the order part goes to a method that is priced for an address.
        $presence = $rules['delivery'][0] === 'required' && $selected !== null && $selected->kind !== DeliveryKind::Fixed ? 'required' : 'nullable';

        return $rules + [
            'destination.region' => [$presence, 'string', Rule::in(Regions::codes())],
            'destination.city' => [$presence, 'string', 'max:'.Destination::MAX_CITY],
            'destination.postal' => ['nullable', 'string', 'regex:/^\d{6}$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        $messages = [
            'destination.region.required' => __('delivery.errors.region_required'),
            'destination.region.in' => __('delivery.errors.region_required'),
            'destination.city.required' => __('delivery.errors.city_required'),
            'destination.postal.regex' => __('delivery.errors.postal_invalid'),
        ];

        // DZ-06: with nothing to choose, the customer is told why.
        if ($this->delivery === '') {
            $messages['delivery.required'] = $this->noDeliveryText();
        }

        return $messages + parent::messages();
    }

    /**
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        return parent::validationAttributes() + [
            'destination.region' => __('delivery.checkout.region'),
            'destination.city' => __('delivery.checkout.city'),
            'destination.postal' => __('delivery.checkout.postal'),
        ];
    }

    protected function deliveryState(?CartSummary $summary, bool $freeDelivery): array
    {
        if ($summary === null) {
            return parent::deliveryState($summary, $freeDelivery);
        }

        $quotes = app(CheckoutQuotes::class)->rows($summary, $this->chosenDestination(), $freeDelivery);
        $available = array_filter($quotes, fn (array $row): bool => $row['quote']->available());

        if (! isset($available[$this->delivery])) {
            // The chosen method does not serve the address: take the first one that does.
            $this->delivery = (string) (array_key_first($available) ?? '');
        }

        $chosen = $quotes[$this->delivery] ?? null;

        return [
            'quotes' => $quotes,
            // A price that is not known yet (no address, the manager sets it) is said in words.
            'deliveryLabel' => $chosen === null || ! $chosen['quote']->known() || $chosen['quote']->isManager() ? ($chosen['label'] ?? '—') : null,
            'noDeliveryText' => $available === [] ? $this->noDeliveryText() : null,
            'regions' => Regions::options(),
        ];
    }

    protected function deliveryShown(?DeliveryPrice $quote, int $price): void
    {
        $this->shownDelivery = $quote !== null && $quote->known() ? ['key' => $this->delivery, 'price' => $price] : ['key' => '', 'price' => 0];
    }

    /** CA-09: an entry of the address book fills the region and the city when it has them. */
    protected function addressPicked(CustomerAddress $entry): void
    {
        if (Regions::exists($entry->region_code) && (string) $entry->city !== '') {
            $this->destination = ['region' => (string) $entry->region_code, 'city' => (string) $entry->city, 'postal' => (string) $entry->postal_code];
        }
    }

    protected function chosenDestination(): ?Destination
    {
        return Destination::make($this->destination['region'] ?? null, $this->destination['city'] ?? null, $this->destination['postal'] ?? null);
    }

    protected function shownDeliveryPrice(): ?int
    {
        return $this->shownDelivery['key'] !== '' && $this->shownDelivery['key'] === $this->delivery ? $this->shownDelivery['price'] : null;
    }

    /** DZ-06: the text of the settings, or the standard one. */
    private function noDeliveryText(): string
    {
        return trim((string) app(DeliverySettings::class)->no_delivery_text) ?: __('delivery.checkout.no_delivery');
    }
}
