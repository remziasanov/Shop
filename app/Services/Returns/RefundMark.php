<?php

declare(strict_types=1);

namespace App\Services\Returns;

use Carbon\CarbonInterface;

/**
 * RT-13: the data of «Отметить возврат денег»: when the money went back and how.
 */
final readonly class RefundMark
{
    public function __construct(
        public ?CarbonInterface $paidAt = null,
        public ?string $method = null,
    ) {}
}
