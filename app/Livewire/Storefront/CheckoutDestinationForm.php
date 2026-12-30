<?php

declare(strict_types=1);

namespace App\Livewire\Storefront;

use App\Enums\CarrierService;
use App\Enums\DeliveryKind;
use App\Livewire\Storefront\Concerns\PicksPickupPoint;
use App\Models\CustomerAddress;
use App\Models\DeliveryCity;
use App\Services\Cart\CartSummary;
use App\Services\Delivery\CheckoutQuotes;
use App\Services\Delivery\CityKey;
use App\Services\Delivery\DeliveryFeatures;
use App\Services\Delivery\DeliveryPrice;
use App\Services\Delivery\Destination;
use App\Services\Delivery\Hints\AddressHints;
use App\Services\Delivery\Regions;
use App\Services\Sales\CheckoutMethods;
use App\Settings\DeliverySettings;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;

/**
 * The checkout of a shop that offers a zones or carrier method (DZ-03, DZ-08, DL-11): {@see CheckoutForm} with a region,
 * a city, a price per method and the choice of a pickup point. The checkout page mounts it only then, so the plain
 * checkout keeps its state and HTML. All pricing is in {@see CheckoutQuotes}; OrderService prices the chosen method
 * again without asking any service; a submit that finds no price is answered by the next render, which does ask.
 */
class CheckoutDestinationForm extends CheckoutForm
{
    use PicksPickupPoint;

    /** Text typed into the city field, for the suggestions only (DZ-03). */
    public string $cityQuery = '';

    /** @var array{region: mixed, city: mixed, postal: mixed} typed by the customer */
    public array $destination = ['region' => '', 'city' => '', 'postal' => ''];

    /** @var array{key: string, price: int, term?: string} the price and term the page showed last, only compared (DZ-08) */
    #[Locked]
    public array $shownDelivery = ['key' => '', 'price' => 0, 'term' => ''];

    /** PP-07: another address, another list of points. */
    public function updatedDestination(): void
    {
        $this->pickupPointId = '';
        $this->pointSearch = '';
        $this->mapOpen = false;
        // AH-06: a city the hint service named joins the list of cities.
        app(AddressHints::class)->rememberCity($this->destination['region'] ?? null, $this->destination['city'] ?? null);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    protected function rules(): array
    {
        $rules = parent::rules();
        $selected = app(CheckoutMethods::class)->delivery($this->delivery);
        // Required when the order part goes to a method that is priced for an address.
        $presence = $rules['delivery'][0] === 'required' && $selected !== null && $selected->kind !== DeliveryKind::Fixed ? 'required' : 'nullable';

        $pickup = $presence === 'required' && $selected->carrier?->service === CarrierService::Pickup;

        return $rules + [
            'pickupPointId' => [$pickup ? 'required' : 'nullable', 'integer'],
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
            'pickupPointId.required' => __('delivery.errors.pickup_required'),
            'pickupPointId.integer' => __('delivery.errors.pickup_required'),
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

        $checkout = app(CheckoutQuotes::class);
        $destination = $this->chosenDestination();
        // Also after a submit that found nothing stored: the service is asked here, outside the order transaction.
        $quotes = $checkout->rows($summary, $destination, $freeDelivery);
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
            'cities' => $this->citySuggestions(),
            'pickup' => $this->pickupState($chosen['method'] ?? null, $destination, $checkout->parcel($summary)),
            // NF-132: named under the button when a service takes the parcel.
            'carrierName' => ($chosen['method'] ?? null)?->carrier?->carrier->label(),
        ];
    }

    protected function deliveryShown(?DeliveryPrice $quote, int $price): void
    {
        $this->shownDelivery = $quote !== null && $quote->known()
            ? ['key' => $this->delivery, 'price' => $price, 'term' => (string) $quote->term()]
            : ['key' => '', 'price' => 0, 'term' => ''];
    }

    protected function shownDeliveryTerm(): ?string
    {
        // A page opened before the term was remembered sends none: it is not compared.
        return $this->shownDelivery['key'] !== '' && $this->shownDelivery['key'] === $this->delivery ? ($this->shownDelivery['term'] ?? null) : null;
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

    protected function chosenPickupPoint(): ?int
    {
        return is_numeric($this->pickupPointId) ? (int) $this->pickupPointId : null;
    }

    /**
     * PP-03: up to 10 cities of the region that start with the typed text; null while the services are off.
     *
     * @return list<string>|null
     */
    private function citySuggestions(): ?array
    {
        if (! app(DeliveryFeatures::class)->carriers()) {
            return null;
        }

        $region = (string) (is_scalar($this->destination['region'] ?? null) ? $this->destination['region'] : '');
        // The key has no wildcard characters but «%» and «_» typed by hand.
        $key = str_replace(['%', '_'], '', CityKey::of(mb_substr($this->cityQuery, 0, Destination::MAX_CITY)));

        if (! Regions::exists($region) || mb_strlen($key) < 2) {
            return [];
        }

        return array_values(DeliveryCity::query()->where('region_code', $region)->where('city_key', 'like', $key.'%')
            ->orderByDesc('points_count')->orderBy('name')->limit(10)->pluck('name')->map(fn (mixed $n): string => (string) $n)->all());
    }

    /** DZ-06: the text of the settings, or the standard one. */
    private function noDeliveryText(): string
    {
        return trim((string) app(DeliverySettings::class)->no_delivery_text) ?: __('delivery.checkout.no_delivery');
    }
}
