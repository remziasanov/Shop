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

    /** GC-18: a code was typed for this order (or the manual order form); only such a certificate can be debited. */
    public const REDEEM = 'redeem';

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

    /** Whether the grant is there, without spending it. */
    public function has(int $certificateId, string $purpose, int $userId): bool
    {
        $grant = $this->session->get($this->key($certificateId, $purpose));

        return is_array($grant) && ($grant['user'] ?? null) === $userId;
    }

    private function key(int $certificateId, string $purpose): string
    {
        return 'certificate_grant.'.$purpose.'.'.$certificateId;
    }
}
