<?php

declare(strict_types=1);

namespace App\Livewire\Storefront;

use App\Enums\AgeRestriction;
use App\Enums\PhoneVerificationPurpose;
use App\Exceptions\SalesException;
use App\Livewire\Storefront\Concerns\RequiresOpenShop;
use App\Livewire\Storefront\Concerns\SalesFormSupport;
use App\Livewire\Storefront\Concerns\SelectsVariant;
use App\Livewire\Storefront\Concerns\VerifiesPhone;
use App\Models\Customer;
use App\Models\Product;
use App\Services\Access\ViewerContext;
use App\Services\Age\AgeGate;
use App\Services\Bundles\BundleAvailability;
use App\Services\Orders\OrderService;
use App\Services\Orders\ReservationData;
use App\Services\PhoneVerification\PhoneVerificationGate;
use App\Services\Sales\AvailabilityService;
use App\Settings\SalesSettings;
use App\Support\QtyLimit;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/**
 * «Зарезервировать» modal of the product page (SF-50, SF-51).
 */
class ReservationForm extends Component
{
    use RequiresOpenShop;
    use SalesFormSupport;
    use SelectsVariant;
    use VerifiesPhone;

    #[Locked]
    public int $productId;

    /** Opened on load (?reserve=1 from a product card). */
    public bool $open = false;

    public int|string $qty = 1;

    public string $name = '';

    public string $phone = '';

    public string $email = '';

    public string $desiredDate = '';

    public string $comment = '';

    public bool $consent = false;

    /** AG-11: «Мне исполнилось N лет», shown when the product is restricted. */
    public bool $ageConfirmed = false;

    /**
     * @return array<string, array<int, mixed>>
     */
    protected function rules(): array
    {
        $product = $this->product();
        $unit = $product !== null ? ($this->unitOf($product) ?? $product) : null;
        $max = $unit !== null ? app(AvailabilityService::class)->actionsFor($unit)->maxReserveQty : null;

        return $this->contactRules() + $this->ageRules() + [
            'qty' => ['required', 'integer', 'min:1', 'max:'.min($max ?? QtyLimit::MAX, QtyLimit::MAX)],
            'desiredDate' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return $this->contactMessages() + $this->ageMessages() + [
            'qty.max' => __('sales.errors.reservation_qty', ['max' => ':max']),
            'desiredDate.date_format' => __('sales.errors.desired_date'),
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        return $this->contactAttributes() + ['desiredDate' => __('storefront_sales.fields.desired_date')];
    }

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
        $this->resetErrorBag('form');
        $this->normalizeEmailInput();
        $this->validate();
        $this->placeReservation();
    }

    public function submit(): void
    {
        // The code step is open: Enter and the main button mean «Подтвердить».
        if ($this->pvActive) {
            $this->confirmPhoneCode();

            return;
        }

        $product = $this->product();
        $this->resetErrorBag('form');

        if ($product === null) {
            $this->addError('form', __('sales.errors.reservation_unavailable'));

            return;
        }

        if ($this->unitOf($product) === null) {
            $this->addError('form', $this->variantError($product));

            return;
        }

        $this->normalizeEmailInput();
        $this->validate();

        if (! $this->passesGuard()) {
            return;
        }

        // PV-13 б: the call starts only after the rest of the form is valid.
        $gate = app(PhoneVerificationGate::class);
        $customer = $this->pvCustomer();

        if ($gate->accountBlocked($customer)) {
            $this->addError('form', __('phone_verification.errors.account_locked'));

            return;
        }

        if ($gate->guestNeedsVerification($customer, false, true, false, 0)
            && ! $gate->isPhoneVerified($this->phone, $this->pvPurpose(), $customer, PhoneVerificationGate::session())
            && ! $gate->wasSkipped($this->phone, $this->pvPurpose(), PhoneVerificationGate::session())
            && ! $this->beginPhoneVerification($this->phone)) {
            return;
        }

        $this->placeReservation();
    }

    private function placeReservation(): void
    {
        $product = $this->product();
        $orders = app(OrderService::class);

        if ($product === null) {
            $this->addError('form', __('sales.errors.reservation_unavailable'));

            return;
        }

        try {
            $desired = $this->desiredDate !== '' ? Carbon::createFromFormat('Y-m-d', $this->desiredDate) : null;
        } catch (Throwable) {
            $desired = null;
        }

        try {
            $order = $orders->createReservation($product, new ReservationData(
                qty: (int) $this->qty,
                name: $this->name,
                phone: $this->phone,
                email: $this->email !== '' ? $this->email : null,
                desiredDate: $desired ?: null,
                comment: $this->comment !== '' ? $this->comment : null,
                consent: $this->consent,
                ip: $this->clientIp(),
                userAgent: $this->clientUserAgent(),
                ageConfirmed: $this->ageConfirmed,
                promoLinkId: $this->promoLinkId(),
                channel: $this->orderChannel(),
                source: $this->trafficSource(),
            ), $this->selectedVariantId(), $this->chosenVariants());
        } catch (SalesException $e) {
            $this->addError('form', $e->getMessage());

            return;
        }

        $this->recordMarketingConsent();
        $this->markPurchase([$order->uuid]);
        $this->redirectRoute('order.thanks', ['uuid' => $order->uuid]);
    }

    /**
     * BN-65: the variants of the choosable rows; only {@see BundleReservationForm} has any.
     *
     * @return array<int, int>
     */
    protected function chosenVariants(): array
    {
        return [];
    }

    public function render(AvailabilityService $availability, SalesSettings $settings): View
    {
        $product = $this->product();
        $unit = $product !== null ? ($this->unitOf($product) ?? $product) : null;
        $actions = $unit !== null ? $availability->actionsFor($unit) : null;

        return view('livewire.storefront.reservation-form', [
            'product' => $product,
            'actions' => $actions,
            'reservedUntil' => now()->addHours($settings->reservation_hours),
            'viaCart' => $settings->reservation_via_cart,
            'consentLink' => $this->consentLink(),
            'marketingCheckbox' => $this->marketingCheckbox(),
            'ageLevel' => $this->ageLevel(),
            'mustSignIn' => $this->mustSignIn(),
            'accountLocked' => app(PhoneVerificationGate::class)->accountBlocked($this->pvCustomer()),
        ]);
    }

    /**
     * AG-11: the age to confirm for this product (null: gate off or not restricted).
     */
    protected function ageLevel(): ?AgeRestriction
    {
        $product = $this->product();

        return $product !== null ? app(AgeGate::class)->requiredForProducts([$product]) : null;
    }

    /** Loaded once per request (rules(), submit() and render() all need it). */
    private ?Product $loadedProduct = null;

    private bool $productLoaded = false;

    private function product(): ?Product
    {
        if (! $this->productLoaded) {
            $this->loadedProduct = Product::query()->storefront()->find($this->productId);
            $this->productLoaded = true;

            if ($this->loadedProduct !== null) {
                app(BundleAvailability::class)->forView($this->loadedProduct);
            }
        }

        return $this->loadedProduct;
    }
}
