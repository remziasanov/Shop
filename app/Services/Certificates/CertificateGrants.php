<?php

declare(strict_types=1);

namespace App\Services\Certificates;

use Illuminate\Contracts\Session\Session;

/**
 * GC-05, GC-32: a one-time permission to open a page or a file with a code, set by the action that was just allowed and
 * spent by the next request. It holds ids only — a code never goes into the session or a Livewire component.
 */
final class CertificateGrants
{
    public const SCREEN = 'screen';

    public const PDF = 'pdf';

    /** GC-05: «Отправить» right after the issue. */
    public const SEND = 'send';

    /** GC-18: minutes a typed code allows the debit of its certificate. */
    public const REDEEM_MINUTES = 15;

    public function __construct(private readonly Session $session) {}

    public function put(int $certificateId, string $purpose, int $userId, bool $justIssued = false): void
    {
        $this->session->put($this->key($certificateId, $purpose), ['user' => $userId, 'issued' => $justIssued]);
    }

    /**
     * Spends the grant; null when this user has none.
     *
     * @return array{user: int, issued: bool}|null
     */
    public function pull(int $certificateId, string $purpose, int $userId): ?array
    {
        $grant = $this->session->pull($this->key($certificateId, $purpose));

        return is_array($grant) && ($grant['user'] ?? null) === $userId ? ['user' => $userId, 'issued' => (bool) ($grant['issued'] ?? false)] : null;
    }

    /**
     * GC-18: a code was typed for this order (null: the manual order form); only that certificate, on that order, may be
     * debited, for {@see REDEEM_MINUTES} minutes.
     */
    public function allowRedeem(int $certificateId, ?int $orderId, int $userId): void
    {
        $this->session->put($this->redeemKey($certificateId, $orderId), ['user' => $userId, 'until' => now()->addMinutes(self::REDEEM_MINUTES)->getTimestamp()]);
    }

    public function mayRedeem(int $certificateId, ?int $orderId, int $userId): bool
    {
        $grant = $this->session->get($this->redeemKey($certificateId, $orderId));

        return is_array($grant) && ($grant['user'] ?? null) === $userId && (int) ($grant['until'] ?? 0) > now()->getTimestamp();
    }

    public function spendRedeem(int $certificateId, ?int $orderId): void
    {
        $this->session->forget($this->redeemKey($certificateId, $orderId));
    }

    private function redeemKey(int $certificateId, ?int $orderId): string
    {
        return 'certificate_grant.redeem.'.($orderId ?? 'new').'.'.$certificateId;
    }

    private function key(int $certificateId, string $purpose): string
    {
        return 'certificate_grant.'.$purpose.'.'.$certificateId;
    }
}
