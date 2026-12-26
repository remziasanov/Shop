<?php

declare(strict_types=1);

namespace App\Services\Certificates;

use App\Models\GiftCertificate;

/**
 * The answer to a typed code (GC-11). `error` is null only for a usable certificate; an expired or used one is told
 * apart only to a person who knows the right code, everything else reads the same. `wait` > 0: too many attempts,
 * the code was not looked at.
 */
final readonly class CertificateLookup
{
    public function __construct(
        public ?GiftCertificate $certificate,
        public ?string $error,
        public int $wait = 0,
    ) {}

    /** The code exists and may be told apart: usable, expired or used. */
    public function known(): bool
    {
        return $this->certificate !== null;
    }
}
