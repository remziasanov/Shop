<?php

declare(strict_types=1);

namespace App\Services\Marketing;

/**
 * The rows refused during this worker run (ML-07): a singleton, so it lives as long as the queue worker process.
 */
final class RefusalMemory
{
    /** @var array<int, true> */
    private array $rows = [];

    public function remember(int $messageId): void
    {
        $this->rows[$messageId] = true;
    }

    public function has(int $messageId): bool
    {
        return isset($this->rows[$messageId]);
    }
}
