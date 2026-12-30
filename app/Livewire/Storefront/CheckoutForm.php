<?php

declare(strict_types=1);

namespace App\Livewire\Storefront;

use App\Enums\AgeRestriction;
use App\Enums\CheckoutChoice;
use App\Enums\DeliveryKind;
use App\Enums\OrderChannel;
use App\Enums\PhoneVerificationPurpose;
use App\Exceptions\CartChangedException;
use App\Exceptions\SalesException;
use App\Livewire\Storefront\Concerns\HandlesCertificate;
use App\Livewire\Storefront\Concerns\HandlesPoints;
use App\Livewire\Storefront\Concerns\HandlesPromoCode;
use App\Livewire\Storefront\Concerns\RequiresOpenShop;
use App\Livewire\Storefront\Concerns\SalesFormSupport;
use App\Livewire\Storefront\Concerns\VerifiesPhone;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Services\Access\ViewerContext;
use App\Services\Age\AgeGate;
use App\Services\B2b\Credit\CreditService;
use App\Services\Cart\CartService;
use App\Services\Cart\CartSummary;
use App\Services\Certificates\CertificateFeatures;
use App\Services\Customers\Companies\CompanyAccess;
use App\Services\Customers\CustomerAddressService;
use App\Services\Delivery\DeliveryPrice;
use App\Services\Delivery\DeliveryPricing;
use App\Services\Delivery\Destination;
use App\Services\Discounts\AutoDiscounts;
use App\Services\Loyalty\LoyaltyHints;
use App\Services\Orders\CheckoutData;
use App\Services\Orders\OrderService;
use App\Services\PhoneVerification\PhoneVerificationGate;
use App\Services\Sales\CheckoutMethods;
use App\Settings\ReviewSettings;
use App\Settings\SalesSettings;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/**
 * Checkout (SF-44…46, SF-48, SF-71). The order summary follows the chosen delivery method (SF-45); prices and
 * totals are recalculated by {@see OrderService::createFromCart()}, never taken from the form.
 */
class CheckoutForm extends Component
{
    use HandlesCertificate;
    use HandlesPoints;
    use HandlesPromoCode;
    use RequiresOpenShop;
    use SalesFormSupport;
    use VerifiesPhone;

    public string $name = '';

    public string $phone = '';

    public string $email = '';

    public string $delivery = '';

    public string $address = '';

    public string $payment = '';

    public string $comment = '';

    public bool $consent = false;

    /** AG-11: «Мне исполнилось N лет», shown when the cart holds restricted products. */
    public bool $ageConfirmed = false;

    /** CO-05: the key of the shown company among the locked «shown» values (no cart row has it). */
    private const SHOWN_COMPANY = -3;

    /** CA-09: id of the chosen entry of the address book (a signed-in customer only). */
    public ?int $addressId = null;

    /** MR-04: where the `flexible` rows go: `order` or `reservation`. */
    public string $choice = 'order';

    /** MR-06: the optional desired pickup date of the reservation (Y-m-d). */
    public string $desiredDate = '';

    /**
     * MR-02: the part (`order` / `reservation`) every cart row had when the page was last rendered, by cart item id.
     *
     * @var array<int, string>
     */
    #[Locked]
    public array $shownTargets = [];

    /**
     * DS-15: the total discount (automatic and promo, kopecks) the page showed last; only compared, never used in the
     * calculation. Null while automatic discounts are off.
     */
    #[Locked]
    public ?int $shownDiscount = null;

    /** RV-27: «Напомнить оценить покупку» (only while the reminders are on). */
    public bool $reviewRequest = false;

    public function mount(CheckoutMethods $methods): void
    {
        $this->delivery = $methods->deliveries()[0]->key ?? '';
        $this->payment = $methods->payments()[0]->key ?? '';
    }

    /**
     * CA-09: a signed-in customer starts with the default address of the address book, including its recipient and
     * phone. Runs after the profile prefill of SalesFormSupport (which would otherwise overwrite them).
     */
    protected function afterSalesFormPrefill(): void
    {
        $customer = app(ViewerContext::class)->customer();
        $default = $customer !== null ? app(CustomerAddressService::class)->listFor($customer)->first() : null;

        if ($default !== null) {
            $this->addressId = $default->id;
            $this->updatedAddressId($default->id);
        }
    }

    /**
     * CA-09: picking an entry of the address book fills the address field (only the customer's own entries count).
     */
    public function updatedAddressId(mixed $value): void
    {
        $customer = app(ViewerContext::class)->customer();
        $entry = $customer !== null && is_numeric($value) ? app(CustomerAddressService::class)->find($customer, (int) $value) : null;

        if ($entry !== null) {
            $this->address = $entry->address;
            $this->addressPicked($entry);

            // The entry also carries its recipient and phone; empty values keep what the profile filled in.
            if ($entry->recipient_name !== '') {
                $this->name = $entry->recipient_name;
            }

            if ($entry->phone !== '') {
                $this->phone = $entry->phone;
            }
        } else {
            $this->addressId = null;
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    protected function rules(): array
    {
        $methods = app(CheckoutMethods::class);
        // MR-06: delivery and payment are asked (and required) only when something goes to the order.
        $summary = $this->summary();
        $needsOrder = $summary === null || $summary->hasOrder;
        $requiresAddress = $needsOrder && ($methods->delivery($this->delivery)->requiresAddress ?? false);

        $paymentKeys = array_map(fn ($o) => $o->key, $methods->payments());
        $customer = app(ViewerContext::class)->customer();
        $credit = app(CreditService::class);

        // CR-04: deferred payment is accepted by the form while the buyer has terms; OrderService checks the rest.
        if ($customer !== null && $credit->enabled() && $credit->accountFor($customer) !== null) {
            $paymentKeys[] = CreditService::KEY;
        }

        return $this->contactRules() + $this->ageRules() + [
            'choice' => ['required', Rule::in(array_map(fn (CheckoutChoice $c): string => $c->value, CheckoutChoice::cases()))],
            'desiredDate' => ['nullable', 'date_format:Y-m-d'],
            'delivery' => [$needsOrder ? 'required' : 'nullable', Rule::in(array_map(fn ($o) => $o->key, $methods->deliveries()))],
            'address' => [$requiresAddress ? 'required' : 'nullable', 'string', 'max:500'],
            'payment' => [$needsOrder ? 'required' : 'nullable', Rule::in($paymentKeys)],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return $this->contactMessages() + $this->ageMessages() + [
            'desiredDate.date_format' => __('sales.errors.desired_date'),
            'delivery.required' => __('sales.errors.delivery_invalid'),
            'delivery.in' => __('sales.errors.delivery_invalid'),
            'address.required' => __('sales.errors.address_required'),
            'payment.required' => __('sales.errors.payment_invalid'),
            'payment.in' => __('sales.errors.payment_invalid'),
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        return $this->contactAttributes() + [
            'desiredDate' => __('storefront_sales.fields.desired_date'),
            'delivery' => __('storefront_sales.fields.delivery'),
            'address' => __('storefront_sales.fields.address'),
            'payment' => __('storefront_sales.fields.payment'),
        ];
    }

    /**
     * PV-13 г: another number than the verified one resets the verification.
     */
    public function updatedPhone(string $value): void
    {
        $this->resetPhoneVerificationOnChange($value);
    }

    protected function pvPurpose(): PhoneVerificationPurpose
    {
        return PhoneVerificationPurpose::GuestCheckout;
    }

    protected function pvCustomer(): ?Customer
    {
        return app(ViewerContext::class)->customer();
    }

    protected function afterPhoneVerified(): void
    {
        app(CreditService::class)->rememberingAccount(function (): void {
            $this->resetErrorBag('form');
            $this->normalizeEmailInput();
            $this->validate();
            $this->placeRequests();
        });
    }

    public function submit(CartService $carts): void
    {
        // NF-176: the rules and the order service share one look-up of the buyer's terms.
        app(CreditService::class)->rememberingAccount(fn () => $this->handleSubmit($carts));
    }

    private function handleSubmit(CartService $carts): void
    {
        // The code step is open: Enter, the sticky bar and the Telegram main button all mean «Подтвердить».
        if ($this->pvActive) {
            $this->confirmPhoneCode();

            return;
        }

        $cart = $carts->current(request());

        if ($cart === null) {
            $this->redirectRoute('cart');

            return;
        }

        // A page opened before the zones were switched on has no fields for the address: it is loaded again, with them.
        if (static::class === self::class) {
            $method = app(CheckoutMethods::class)->delivery($this->delivery);

            if ($method !== null && $method->kind !== DeliveryKind::Fixed) {
                $this->redirectRoute('checkout');

                return;
            }
        }

        $this->resetErrorBag('form');
        $this->normalizeEmailInput();
        $this->validate();

        if (! $this->passesGuard()) {
            return;
        }

        // PV-13 б: the call starts only now, when the cart is not empty and every field is valid.
        if (! $this->passesPhoneGate()) {
            return;
        }

        $this->placeRequests();
    }

    /**
     * PV-07, PV-13: the guest scenarios and the lock of an unverified account. True: go on (nothing to verify, already
     * verified, or the provider failed and the owner skips); false: the code step is shown or an error was added.
     */
    private function passesPhoneGate(): bool
    {
        $gate = app(PhoneVerificationGate::class);
        $customer = $this->pvCustomer();

        if ($gate->accountBlocked($customer)) {
            $this->addError('form', __('phone_verification.errors.account_locked'));

            return false;
        }

        $summary = $this->summary();
        $orderTotal = $summary !== null && $summary->hasOrder ? $summary->itemsTotal : 0;

        if (! $gate->guestNeedsVerification($customer, $summary !== null && $summary->hasOrder, $summary !== null && $summary->hasReservation, false, $orderTotal)) {
            return true;
        }

        if ($gate->isPhoneVerified($this->phone, $this->pvPurpose(), $customer, PhoneVerificationGate::session()) || $gate->wasSkipped($this->phone, $this->pvPurpose(), PhoneVerificationGate::session())) {
            return true;
        }

        return $this->beginPhoneVerification($this->phone);
    }

    private function placeRequests(): void
    {
        $cart = app(CartService::class)->current(request());
        $orders = app(OrderService::class);

        if ($cart === null) {
            $this->redirectRoute('cart');

            return;
        }

        try {
            $desired = $this->desiredDate !== '' ? Carbon::createFromFormat('Y-m-d', $this->desiredDate) : null;
        } catch (Throwable) {
            $desired = null;
        }

        $summary = $this->summary();
        $hasOrder = $summary === null || $summary->hasOrder;
        $shownRows = $this->shownTargets;
        // GC-14, LP-15: a page that showed nothing showed zero: a certificate or points that apply only now are not taken unseen.
        $shownCertificate = (int) ($shownRows[self::SHOWN_CERTIFICATE] ?? 0);
        unset($shownRows[self::SHOWN_CERTIFICATE]);
        $shownPoints = (int) ($shownRows[self::SHOWN_POINTS] ?? 0);
        unset($shownRows[self::SHOWN_POINTS]);
        $shownCompany = isset($shownRows[self::SHOWN_COMPANY]) ? (int) $shownRows[self::SHOWN_COMPANY] : null;
        unset($shownRows[self::SHOWN_COMPANY]);

        try {
            $result = $orders->checkoutFromCart($cart, new CheckoutData(
                name: $this->name,
                phone: $this->phone,
                email: $this->email !== '' ? $this->email : null,
                deliveryKey: $hasOrder ? $this->delivery : '',
                address: $hasOrder && $this->address !== '' ? $this->address : null,
                paymentKey: $hasOrder ? $this->payment : '',
                comment: $this->comment !== '' ? $this->comment : null,
                consent: $this->consent,
                ip: $this->clientIp(),
                userAgent: $this->clientUserAgent(),
                ageConfirmed: $this->ageConfirmed,
                promoLinkId: $this->promoLinkId(),
                choice: $this->summaryChoice(),
                desiredDate: $desired ?: null,
                shownTargets: $shownRows === [] ? null : $shownRows,
                channel: $this->orderChannel(),
                source: $this->trafficSource(),
                shownDiscount: $this->shownDiscount,
                reviewRequest: $this->reviewRequest,
                destination: $hasOrder ? $this->chosenDestination() : null,
                shownDeliveryPrice: $hasOrder ? $this->shownDeliveryPrice() : null,
                shownDeliveryTerm: $hasOrder ? $this->shownDeliveryTerm() : null,
                pickupPointId: $hasOrder ? $this->chosenPickupPoint() : null,
                shownCertificate: $shownCertificate,
                shownPoints: $shownPoints,
                shownCompany: $shownCompany,
            ));
        } catch (CartChangedException $e) {
            // GC-14: only the certificate changed: the page is shown again with the new figures.
            if ($e->certificate || $e->points) {
                $this->addError('form', $e->reasons[0]);

                return;
            }

            // SF-46: the cart was already corrected; the customer re-checks it and confirms again.
            session()->flash('cart_changed', $e->reasons);
            // MR-07: the rows a reservation was short of; the cart offers «Уменьшить до доступного» for them.
            session()->put('cart_shortages', $e->shortages);
            $this->redirectRoute('cart');

            return;
        } catch (SalesException $e) {
            $this->addError('form', $e->getMessage());

            return;
        }

        $this->recordMarketingConsent();
        $this->markPurchase(array_values(array_filter([$result->order?->uuid, $result->reservation?->uuid])));

        // MR-11: the thanks page lists every request of this checkout (they are linked through `related_order_id`).
        $this->redirectRoute('order.thanks', ['uuid' => $result->primary()->uuid]);
    }

    public function render(CartService $carts, CheckoutMethods $methods, SalesSettings $sales): View
    {
        $cart = $carts->current(request());
        $customer = app(ViewerContext::class)->customer();
        $summary = $this->summary();
        $promo = $this->promoState($cart, $summary);
        // DZ-03: may replace a chosen method that does not serve the address (the destination component).
        $destination = $this->deliveryState($summary, $promo['freeDelivery']);
        $selected = $methods->delivery($this->delivery);
        $hasOrder = $summary !== null && $summary->hasOrder;
        $hasReservation = $summary !== null && $summary->hasReservation;
        $this->shownTargets = $summary === null ? [] : collect($summary->lines)
            ->filter(fn ($l): bool => $l->target !== null)
            // BN-34: a bundle row also remembers the composition shown.
            ->mapWithKeys(fn ($l): array => [$l->item->id => $l->target->value.($l->bundle === null ? '' : ':'.$l->product?->bundle_version)])
            ->all();
        // PM-02: a free delivery code zeroes the price; PM-18: total = items - promo discount + delivery. MR-08: order part only.
        $deliveryPrice = $hasOrder && $selected !== null && ! $promo['freeDelivery']
            ? ($destination['quotes'][$this->delivery]['quote'] ?? app(DeliveryPricing::class)->price($selected, null, null, $summary->itemsTotal))->price
            : 0;
        $this->deliveryShown($destination['quotes'][$this->delivery]['quote'] ?? null, $deliveryPrice);
        $autoDiscount = $promo['pricing']?->autoDiscount() ?? 0;
        $this->shownDiscount = app(AutoDiscounts::class)->enabled() ? $autoDiscount + $promo['discount'] : null;
        // CO-05: what «Покупаю как» showed, compared at submit.
        if (app(CompanyAccess::class)->participates($customer)) {
            $this->shownTargets[self::SHOWN_COMPANY] = (string) (app(CompanyAccess::class)->acting($customer)->companyId ?? 0);
        }

        $reviews = app(ReviewSettings::class);
        $total = ($summary !== null ? $summary->itemsTotal : 0) - $autoDiscount - $promo['discount'] + $deliveryPrice;
        // LP-13: the points after the promo code, before the certificate pays the total.
        $points = $this->pointsState($cart, $summary, $promo['pricing'], $promo['discount'], $hasOrder);
        $spent = ($points['points'] ?? 0) * 100;
        $total -= $spent;

        if ($points !== null && ! $points['guest']) {
            $this->shownTargets[self::SHOWN_POINTS] = (string) $points['points'];
        }

        $certificate = $this->certificateState($cart, $total, $hasOrder);

        if ($certificate !== null) {
            $this->shownTargets[self::SHOWN_CERTIFICATE] = (string) $certificate['amount'];
        }

        // CR-04: deferred payment joins the list, or says below it why it does not.
        $creditOffer = $customer !== null && $hasOrder ? app(CreditService::class)->offer($customer, $total - ($certificate['amount'] ?? 0)) : null;

        return view('livewire.storefront.checkout-form', [
            'summary' => $summary,
            'deliveries' => $summary !== null ? $summary->deliveryOptions : [],
            'payments' => [...$methods->payments(), ...($creditOffer?->option === null ? [] : [$creditOffer->option])],
            'creditReason' => $creditOffer?->reason,
            'selectedDelivery' => $selected,
            'deliveryPrice' => $deliveryPrice,
            'promo' => $promo,
            'total' => $total,
            'certificate' => $certificate,
            'points' => $points,
            // LP-29: empty while the hints are off.
            'accrualHint' => $hasOrder ? app(LoyaltyHints::class)->estimate($customer, app(ViewerContext::class)->group(), $summary->itemsTotal - $autoDiscount - $promo['discount'] - $spent, $total, $certificate['amount'] ?? 0) : null,
            // GC-13: the hint of the reservation block of a mixed cart.
            'certificateReservationHint' => $hasOrder && $hasReservation && app(CertificateFeatures::class)->enabled(),
            'askReviewRequest' => $reviews->enabled && $reviews->requests_enabled,
            'hasOrder' => $hasOrder,
            'hasReservation' => $hasReservation,
            'hasFlexible' => $summary !== null && $summary->hasFlexible,
            'orderLines' => $summary !== null ? array_values(array_filter($summary->lines, fn ($l): bool => $l->target !== CheckoutChoice::Reservation)) : [],
            'reservationLines' => $summary !== null ? array_values(array_filter($summary->lines, fn ($l): bool => $l->target === CheckoutChoice::Reservation)) : [],
            'reservedUntil' => now()->addHours($sales->reservation_hours),
            'consentLink' => $this->consentLink(),
            'marketingCheckbox' => $this->marketingCheckbox(),
            'ageLevel' => $this->ageLevel(),
            'savedAddresses' => $customer !== null ? app(CustomerAddressService::class)->listFor($customer) : [],
            'accountLocked' => app(PhoneVerificationGate::class)->accountBlocked($customer),
        ] + $destination);
    }

    // DZ-03, DZ-08: what {@see CheckoutDestinationForm} adds when a zones or carrier method is offered; nothing here, so the
    // state and the page of a shop with fixed prices only are what they always were.

    /**
     * @return array<string, mixed> view data of the destination fields and the priced methods
     */
    protected function deliveryState(?CartSummary $summary, bool $freeDelivery): array
    {
        return ['quotes' => null, 'deliveryLabel' => null, 'noDeliveryText' => null, 'regions' => []];
    }

    protected function deliveryShown(?DeliveryPrice $quote, int $price): void {}

    protected function addressPicked(CustomerAddress $entry): void {}

    protected function chosenDestination(): ?Destination
    {
        return null;
    }

    protected function shownDeliveryPrice(): ?int
    {
        return null;
    }

    protected function shownDeliveryTerm(): ?string
    {
        return null;
    }

    protected function chosenPickupPoint(): ?int
    {
        return null;
    }

    protected function showsDiscountHint(): bool
    {
        return false;
    }

    protected function pricingChannel(): OrderChannel
    {
        return $this->orderChannel();
    }

    protected function summaryChoice(): CheckoutChoice
    {
        return CheckoutChoice::tryFrom($this->choice) ?? CheckoutChoice::Order;
    }

    private ?CartSummary $loadedSummary = null;

    private bool $summaryLoaded = false;

    /**
     * The cart for the current choice (MR-04), built once per request; null without a cart.
     */
    private function summary(): ?CartSummary
    {
        if (! $this->summaryLoaded) {
            $carts = app(CartService::class);
            $cart = $carts->current(request());
            $this->loadedSummary = $cart !== null ? $carts->summary($cart, $this->summaryChoice()) : null;
            $this->summaryLoaded = true;
        }

        return $this->loadedSummary;
    }

    private ?AgeRestriction $loadedAgeLevel = null;

    private bool $ageLevelLoaded = false;

    /**
     * AG-11: the age to confirm for the products of the cart (null: gate off or nothing restricted).
     */
    protected function ageLevel(): ?AgeRestriction
    {
        if (! $this->ageLevelLoaded) {
            $cart = app(CartService::class)->current(request());
            $products = $cart !== null ? $cart->items()->with('product')->get()->pluck('product')->filter() : [];

            $this->loadedAgeLevel = app(AgeGate::class)->requiredForProducts($products);
            $this->ageLevelLoaded = true;
        }

        return $this->loadedAgeLevel;
    }
}
