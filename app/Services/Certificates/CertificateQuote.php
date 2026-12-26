<?php

declare(strict_types=1);

namespace App\Services\Certificates;

use App\Models\GiftCertificate;

/**
 * What a certificate would pay now (GC-12): `amount` kopecks, 0 with `error` when it cannot be used.
 */
final readonly class CertificateQuote
{
    public function __construct(
        public GiftCertificate $certificate,
        public int $amount,
        public ?string $error = null,
    ) {}
}
