<?php

declare(strict_types=1);

namespace App\Services\Integrations\Api;

/**
 * API-10: how long one write request may process rows. Integer nanoseconds (no fractions in this namespace).
 */
final class ApiWriteBudget
{
    private ?int $deadline = null;

    public function __construct(public readonly int $milliseconds = 10_000) {}

    public function start(): void
    {
        $this->deadline = hrtime(true) + $this->milliseconds * 1_000_000;
    }

    public function spent(): bool
    {
        return $this->deadline !== null && hrtime(true) >= $this->deadline;
    }
}
