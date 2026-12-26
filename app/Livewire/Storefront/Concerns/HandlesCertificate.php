<?php

declare(strict_types=1);

namespace App\Livewire\Storefront\Concerns;

use App\Enums\GiftCertificateStatus;
use App\Models\Cart;
use App\Models\GiftCertificate;
use App\Services\Access\ViewerContext;
use App\Services\Cart\CartService;
use App\Services\Certificates\CertificateFeatures;
use App\Services\Certificates\CertificatePayments;
use App\Services\Certificates\CertificateService;
use App\Support\Money;

/**
 * The «Подарочный сертификат» box of the checkout (GC-10, GC-11). The applied certificate is remembered in the cart
 * (`carts.gift_certificate_id`); the typed code is a method argument and never part of the component state. Everything
 * shown and debited is read again on the server.
 */
trait HandlesCertificate
{
    /**
     * The amount the page showed as paid with the certificate is kept among the locked «shown» values of the page, under
     * key 0 (no cart row has it): only compared at submit (GC-14). A page without a certificate has no such entry, so
     * its state is what it was before (NF-148).
     */
    private const SHOWN_CERTIFICATE = 0;

    public function applyCertificate(#[\SensitiveParameter] string $code): void
    {
        $this->resetErrorBag('certificate');
        $cart = app(CartService::class)->current(request());

        if ($cart === null || ! app(CertificateFeatures::class)->enabled()) {
            return;
        }

        if (trim($code) === '') {
            $this->addError('certificate', __('certificates.checkout.empty'));

            return;
        }

        $lookup = app(CertificateService::class)->findGuarded(mb_substr($code, 0, 100), app(ViewerContext::class)->customer(), (string) request()->ip(), (string) session()->getId());

        if ($lookup->error !== null || $lookup->certificate === null) {
            $this->addError('certificate', (string) $lookup->error);

            return;
        }

        $cart->forceFill(['gift_certificate_id' => $lookup->certificate->id])->save();
    }

    /** GC-10: a certificate bound to the signed-in customer is applied without its code. */
    public function applyOwnCertificate(int $id): void
    {
        $this->resetErrorBag('certificate');
        $cart = app(CartService::class)->current(request());
        $customer = app(ViewerContext::class)->customer();

        if ($cart === null || $customer === null || ! app(CertificateFeatures::class)->enabled()) {
            return;
        }

        $certificate = GiftCertificate::query()->listed()->whereKey($id)->where('customer_id', $customer->id)->first();
        $lookup = $certificate === null ? null : app(CertificateService::class)->judge($certificate, $customer->id);

        if ($lookup === null || $lookup->error !== null) {
            $this->addError('certificate', $lookup->error ?? __('certificates.messages.not_found'));

            return;
        }

        $cart->forceFill(['gift_certificate_id' => $certificate->id])->save();
    }

    public function removeCertificate(): void
    {
        $this->resetErrorBag('certificate');
        $cart = app(CartService::class)->current(request());

        if ($cart !== null && $cart->gift_certificate_id !== null) {
            $cart->forceFill(['gift_certificate_id' => null])->save();
        }
    }

    /**
     * What the box shows for the order part of `$total` kopecks; null (and no query) while certificates are off or there
     * is no order part.
     *
     * @return array{applied: array{tail: string, balance: string, expires: string|null, amount: string, left: string, error: string|null}|null, own: list<array{id: int, tail: string, balance: string}>, amount: int, covers: bool}|null
     */
    protected function certificateState(?Cart $cart, int $total, bool $hasOrder): ?array
    {
        if ($cart === null || ! $hasOrder || ! app(CertificateFeatures::class)->enabled()) {
            return null;
        }

        $customer = app(ViewerContext::class)->customer();
        $certificate = $cart->gift_certificate_id === null ? null : GiftCertificate::query()->listed()->whereKey($cart->gift_certificate_id)->first();

        if ($certificate !== null) {
            $quote = app(CertificatePayments::class)->quote($certificate, $customer?->id, $total);

            return [
                'applied' => [
                    'tail' => $certificate->maskedCode(),
                    'balance' => Money::format(Money::fromRubles($certificate->balance)),
                    'expires' => $certificate->expires_at?->format('d.m.Y'),
                    'amount' => Money::format($quote->amount),
                    'left' => Money::format(Money::fromRubles($certificate->balance) - $quote->amount),
                    'error' => $quote->error,
                ],
                'own' => [],
                'amount' => $quote->amount,
                'covers' => $total > 0 && $quote->amount === $total,
            ];
        }

        $own = [];

        if ($customer !== null && app(CertificateFeatures::class)->used()) {
            $rows = GiftCertificate::query()->listed()
                ->where('customer_id', $customer->id)
                ->where('status', GiftCertificateStatus::Active->value)
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>=', now()))
                ->where('balance', '>', 0)
                ->orderBy('id')
                ->limit(5)
                ->get();

            foreach ($rows as $row) {
                $own[] = ['id' => $row->id, 'tail' => $row->maskedCode(), 'balance' => Money::format(Money::fromRubles($row->balance))];
            }
        }

        return ['applied' => null, 'own' => $own, 'amount' => 0, 'covers' => false];
    }
}
