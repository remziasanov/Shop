<?php

declare(strict_types=1);

namespace App\Livewire\Storefront\Concerns;

use App\Enums\AgeRestriction;
use App\Enums\OrderChannel;
use App\Exceptions\FormGuardException;
use App\Models\TelegramAccount;
use App\Rules\CanonicalEmail;
use App\Services\Access\ViewerContext;
use App\Services\Analytics\PurchaseFlag;
use App\Services\Analytics\TrafficSource;
use App\Services\Analytics\TrafficSourceResolver;
use App\Services\Content\MenuService;
use App\Services\Customers\EmailNormalizer;
use App\Services\Marketing\ConsentPage;
use App\Services\Marketing\ConsentService;
use App\Services\Notifications\MailDeliveryException;
use App\Services\Orders\OrderChannelResolver;
use App\Services\PhoneVerification\PhoneVerificationService;
use App\Services\Sales\FormGuard;
use App\Settings\LegalSettings;
use App\Support\TelegramMode;
use Closure;
use Livewire\Attributes\Locked;
use Throwable;

/**
 * Shared parts of the checkout, reservation and inquiry forms: spam protection (SF-48, D-048), contact field
 * rules (SF-44, SF-71) and the consent link. Server-side rules are authoritative; the Alpine phone mask is cosmetic.
 */
trait SalesFormSupport
{
    /** Signed render timestamp issued with the form (FormGuard). */
    #[Locked]
    public string $formToken = '';

    /** Honeypot: real visitors never see or fill it. */
    public string $website = '';

    /** MB-23: filled with `pwa` by the page script in the installed app; only {@see OrderChannel()} may interpret it. */
    public string $channel = 'web';

    public function mountSalesFormSupport(): void
    {
        $this->formToken = app(FormGuard::class)->issueToken();

        // 17.7: a signed-in customer gets name, phone and e-mail filled in (they can still be changed).
        $customer = app(ViewerContext::class)->customer();

        if ($customer !== null) {
            $this->name = $customer->name;
            $this->phone = (string) $customer->phone;
            $this->email = $customer->email;
        }

        $this->prefillFromTelegram();

        $this->afterSalesFormPrefill();
    }

    /**
     * A form may refine the prefill once the profile and Telegram data are in place (checkout: default address of the
     * address book); the using class overrides it.
     */
    protected function afterSalesFormPrefill(): void {}

    /**
     * TM-05: in the Mini App the name comes from Telegram (first and last name) and the phone is the one Telegram
     * verified (TG-09); what the customer profile already filled stays, and both stay editable.
     */
    private function prefillFromTelegram(): void
    {
        $accountId = TelegramMode::accountId();
        $account = $accountId !== null ? TelegramAccount::query()->find($accountId) : null;

        if ($account === null) {
            return;
        }

        if (trim($this->name) === '') {
            $this->name = trim(trim((string) $account->first_name).' '.trim((string) $account->last_name));
        }

        if (trim($this->phone) === '' && $account->phone_verified_at !== null && $account->phone !== null) {
            $this->phone = $account->phone;
        }
    }

    /**
     * TM-14: the channel of the new request; the client value is only a hint, the server accepts the enum values it
     * allows (OrderChannelResolver).
     */
    protected function orderChannel(): OrderChannel
    {
        return app(OrderChannelResolver::class)->resolve($this->channel);
    }

    /**
     * CA-01, CG-12: the viewer has to sign in before ordering, reserving or inquiring; the form shows a sign-in
     * link instead. The server enforces the same rule in OrderService.
     */
    protected function mustSignIn(): bool
    {
        return ! app(ViewerContext::class)->mayOrder();
    }

    /**
     * Reduces the typed e-mail to its canonical ASCII form before validation, so the order is stored and later linked
     * to an account by one spelling of the address (CA-14). An address without one stays as typed and fails the rule.
     */
    protected function normalizeEmailInput(): void
    {
        $this->email = trim($this->email) === '' ? '' : EmailNormalizer::normalizeOrLower($this->email);
    }

    /**
     * Runs the honeypot / too-fast / rate-limit checks; a failure is shown as the form error.
     */
    protected function passesGuard(): bool
    {
        try {
            app(FormGuard::class)->check($this->website, $this->formToken, (string) request()->ip(), TelegramMode::telegramUserId());
        } catch (FormGuardException $e) {
            $this->addError('form', $e->getMessage());

            return false;
        }

        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    protected function contactRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'phone' => ['required', 'string', 'max:30', $this->phoneRule()],
            'email' => ['bail', 'nullable', 'string', 'max:190', new CanonicalEmail, 'email'],
            'comment' => ['nullable', 'string', 'max:2000'],
            'consent' => ['accepted'],
        ];
    }

    /**
     * AG-11: the age to confirm (null = no checkbox). Forms with restricted products override it.
     */
    protected function ageLevel(): ?AgeRestriction
    {
        return null;
    }

    /**
     * AG-11: the age checkbox is required exactly when the form's products are restricted (the using component
     * provides ageLevel()). The server re-checks it in OrderService, independent of the form.
     *
     * @return array<string, array<int, mixed>>
     */
    protected function ageRules(): array
    {
        return $this->ageLevel() !== null ? ['ageConfirmed' => ['accepted']] : [];
    }

    /**
     * @return array<string, string>
     */
    protected function ageMessages(): array
    {
        $level = $this->ageLevel();

        return $level !== null ? ['ageConfirmed.accepted' => __('age_gate.errors.confirm_required', ['age' => $level->minAge()])] : [];
    }

    protected function phoneRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (app(PhoneVerificationService::class)->contactPhone(is_string($value) ? $value : null) === null) {
                $fail(__('sales.errors.phone_invalid'));
            }
        };
    }

    /**
     * @return array<string, string>
     */
    protected function contactMessages(): array
    {
        return [
            'name.required' => __('sales.errors.name_required'),
            'consent.accepted' => __('sales.errors.consent_required'),
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function contactAttributes(): array
    {
        return [
            'name' => __('storefront_sales.fields.name'),
            'phone' => __('storefront_sales.fields.phone'),
            'email' => __('storefront_sales.fields.email'),
            'comment' => __('storefront_sales.fields.comment'),
            'consent' => __('storefront_sales.fields.consent'),
            'qty' => __('storefront_sales.fields.qty'),
        ];
    }

    /**
     * Consent label and link for the form view (SF-71): the consent page when one is chosen and active,
     * otherwise no link (the text stays).
     *
     * @return array{text: string, url: string|null}
     */
    protected function consentLink(): array
    {
        return [
            'text' => app(LegalSettings::class)->consent_text,
            'url' => app(MenuService::class)->consentLink()['url'] ?? null,
        ];
    }

    /** SB-04: the advertising checkbox of checkout and reservation, unticked. */
    public bool $marketingConsent = false;

    /**
     * SB-04: the checkbox is offered to a signed-in customer without consent only; null otherwise.
     *
     * @return array{text: string, url: string|null}|null
     */
    protected function marketingCheckbox(): ?array
    {
        $customer = app(ViewerContext::class)->customer();

        return app(ConsentService::class)->mayAskAtCheckout($customer) ? app(ConsentPage::class)->checkbox() : null;
    }

    /** Records a ticked box of a placed request; the service decides whether it counts (SB-04, D-291). */
    protected function recordMarketingConsent(): void
    {
        $customer = app(ViewerContext::class)->customer();

        if (! $this->marketingConsent || $customer === null) {
            return;
        }

        try {
            app(ConsentService::class)->grantAtCheckout($customer, $this->clientIp(), $this->clientUserAgent());
        } catch (Throwable $e) {
            // The request is placed already: the customer must get to «Спасибо», consent can be given in the cabinet.
            report(MailDeliveryException::sanitize($e, anyAddress: true));
        }
    }

    /**
     * PM-24: the promo link of the `shop_pl` cookie (last click). The service checks that the link still exists; a
     * forged or stale value is simply ignored there.
     */
    protected function promoLinkId(): ?int
    {
        $value = request()->cookie('shop_pl');

        return is_string($value) && preg_match('/^[1-9][0-9]{0,17}$/', $value) === 1 ? (int) $value : null;
    }

    /**
     * AN-16: the first traffic source of this browser (the cookie, else the session).
     */
    protected function trafficSource(): ?TrafficSource
    {
        return app(TrafficSourceResolver::class)->current(request());
    }

    /**
     * AN-07, AN-08: marks the new requests, so that «Спасибо» sends them to Metrika once.
     *
     * @param  list<string>  $uuids
     */
    protected function markPurchase(array $uuids): void
    {
        app(PurchaseFlag::class)->put($uuids);
    }

    protected function clientIp(): string
    {
        return (string) request()->ip();
    }

    protected function clientUserAgent(): ?string
    {
        $agent = request()->userAgent();

        return $agent !== null ? mb_substr($agent, 0, 500) : null;
    }
}
