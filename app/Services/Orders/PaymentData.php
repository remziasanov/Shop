<?php

declare(strict_types=1);

namespace App\Services\Orders;

use Carbon\CarbonInterface;

/**
 * One payment or refund as a form asks for it (PS-04). Money is integer kopecks; everything is re-checked by
 * {@see PaymentLedger}.
 */
final readonly class PaymentData
{
    public function __construct(
        public int $amount,
        public ?CarbonInterface $paidAt = null,
        public ?string $method = null,
        public ?string $comment = null,
        public bool $allowOverpayment = false,
        public bool $notify = false,
        /** CR-08: why a refund may raise a deferred debt above the limit (`credit.override`). */
        public ?string $creditReason = null,
    ) {}
}
