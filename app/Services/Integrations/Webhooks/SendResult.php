<?php

declare(strict_types=1);

namespace App\Services\Integrations\Webhooks;

use App\Enums\WebhookFailure;

/**
 * The outcome of one request: the status code, the kind of the failure and the time. The body of the answer is never kept.
 */
final readonly class SendResult
{
    public function __construct(
        public ?WebhookFailure $failure,
        public ?int $status,
        public int $durationMs,
        public ?int $retryAfter = null,
        public bool $slowCheck = false,
    ) {}

    /** WH-09: a slow receiver, or a name whose check (DNS) was slow. */
    public function slow(): bool
    {
        return $this->slowCheck || $this->durationMs > WebhookBreaker::SLOW_MS;
    }

    public function successful(): bool
    {
        return $this->failure === null;
    }
}
