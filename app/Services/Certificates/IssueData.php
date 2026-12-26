<?php

declare(strict_types=1);

namespace App\Services\Certificates;

use App\Enums\CertificateBasis;
use Carbon\CarbonInterface;

/**
 * The form «Выпустить сертификат» (GC-05). Amounts are kopecks; no expiry date = no expiry.
 */
final readonly class IssueData
{
    public function __construct(
        public int $amount,
        public CertificateBasis $basis,
        public string $reason,
        public ?CarbonInterface $expiresAt = null,
        public ?int $saleAmount = null,
        public ?string $saleDocument = null,
        public ?int $customerId = null,
        public ?string $recipientName = null,
        public ?string $recipientEmail = null,
        public ?string $message = null,
    ) {}
}
