<?php

declare(strict_types=1);

namespace App\Livewire\Storefront;

use App\Enums\StockSubscriptionChannel;
use App\Exceptions\FormGuardException;
use App\Livewire\Storefront\Concerns\RequiresOpenShop;
use App\Livewire\Storefront\Concerns\SelectsVariant;
use App\Models\Customer;
use App\Models\Product;
use App\Models\TelegramAccount;
use App\Rules\CanonicalEmail;
use App\Services\Access\ViewerContext;
use App\Services\Content\MenuService;
use App\Services\Customers\EmailNormalizer;
use App\Services\Sales\AvailabilityService;
use App\Services\Sales\FormGuard;
use App\Services\Stock\BackInStockEligibility;
use App\Services\Stock\BackInStockService;
use App\Support\TelegramMode;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * «Сообщить о поступлении» modal of the product page (BS-01…BS-03, BS-05). The answer after a submit is the same
 * whether the address already waits for the product or not.
 */
class StockSubscriptionForm extends Component
{
    use RequiresOpenShop;
    use SelectsVariant;

    #[Locked]
    public int $productId;

    /** Opened on load (?notify=1 from a product card). */
    public bool $open = false;

    public string $email = '';

    public bool $consent = false;

    /** `email` or `telegram`; only asked when both work. */
    public string $channel = 'email';

    public bool $sent = false;

    /**
     * Variant keys (0 = a product without variants) the signed-in customer already waits for (BS-09).
     *
     * @var list<int>
     */
    #[Locked]
    public array $subscribed = [];

    #[Locked]
    public string $formToken = '';

    /** Honeypot: real visitors never see or fill it. */
    public string $website = '';

    public function mount(BackInStockService $service, FormGuard $guard): void
    {
        $this->formToken = $guard->issueToken();
        $this->channel = TelegramMode::active() ? StockSubscriptionChannel::Telegram->value : StockSubscriptionChannel::Email->value;
        $customer = $this->customer();

        if ($customer !== null) {
            $this->subscribed = $service->subscribedKeys($customer, $this->productId);
        }
    }

    public function submit(BackInStockService $service, BackInStockEligibility $eligibility, AvailabilityService $availability, FormGuard $guard): void
    {
        $this->resetErrorBag();
        $viewer = app(ViewerContext::class);

        if ($viewer->isPreview()) {
            $this->addError('form', __('customer_groups.storefront.preview_blocked'));

            return;
        }

        $product = $this->product();

        if ($product === null || ! $eligibility->enabled()) {
            $this->addError('form', __('back_in_stock.errors.unavailable'));

            return;
        }

        $unit = $this->unitOf($product);

        if ($unit === null) {
            $this->addError('form', $this->variantError($product));

            return;
        }

        if (! $eligibility->shows($availability->actionsFor($unit))) {
            $this->addError('form', __('back_in_stock.errors.unavailable'));

            return;
        }

        $customer = $this->customer();
        $account = $service->telegramAccountFor($customer);
        $channel = $this->chosenChannel($customer, $account);

        if ($customer === null && $channel === StockSubscriptionChannel::Email) {
            $this->email = trim($this->email) === '' ? '' : EmailNormalizer::normalizeOrLower($this->email);
            $this->validate(
                [
                    'email' => ['bail', 'required', 'string', 'max:190', new CanonicalEmail, 'email'],
                    'consent' => ['accepted'],
                ],
                ['consent.accepted' => __('sales.errors.consent_required')],
                ['email' => __('storefront_sales.fields.email'), 'consent' => __('storefront_sales.fields.consent')],
            );
        }

        try {
            $guard->check($this->website, $this->formToken, (string) request()->ip(), TelegramMode::telegramUserId());
            $service->subscribe($product, $unit instanceof Product ? null : $unit, $channel, $customer, $this->email, $account, (string) request()->ip());
        } catch (FormGuardException $e) {
            $this->addError('form', $e->getMessage());

            return;
        }

        $this->sent = true;

        if ($customer !== null) {
            $this->subscribed = array_values(array_unique([...$this->subscribed, $unit instanceof Product ? 0 : $unit->id]));
        }
    }

    public function render(BackInStockService $service, BackInStockEligibility $eligibility, AvailabilityService $availability): View
    {
        $product = $this->product();
        $variantMode = $product !== null && $product->has_variants;
        // A card with variants: the picker of the page shows the button for the variants that need it.
        $shown = $product !== null && $eligibility->enabled() && ($variantMode || $eligibility->shows($availability->actionsFor($product)));
        $customer = $shown ? $this->customer() : null;
        $account = $shown ? $service->telegramAccountFor($customer) : null;
        $guestEmail = $shown && $customer === null && $account === null;

        return view('livewire.storefront.stock-subscription-form', [
            'shown' => $shown,
            'variantMode' => $variantMode,
            'customer' => $customer,
            'account' => $account,
            'guestEmail' => $guestEmail,
            'consentLink' => $guestEmail ? [
                'text' => __('back_in_stock.consent'),
                'url' => app(MenuService::class)->consentLink()['url'] ?? null,
            ] : null,
        ]);
    }

    private function chosenChannel(?Customer $customer, ?TelegramAccount $account): StockSubscriptionChannel
    {
        return match (true) {
            $account === null => StockSubscriptionChannel::Email,
            $customer === null => StockSubscriptionChannel::Telegram,
            default => StockSubscriptionChannel::tryFrom($this->channel) ?? StockSubscriptionChannel::Email,
        };
    }

    private function customer(): ?Customer
    {
        return app(ViewerContext::class)->customer();
    }

    private ?Product $loadedProduct = null;

    private function product(): ?Product
    {
        return $this->loadedProduct ??= Product::query()->storefront()->find($this->productId);
    }
}
