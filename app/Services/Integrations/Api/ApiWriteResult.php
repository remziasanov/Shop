<?php

declare(strict_types=1);

namespace App\Services\Integrations\Api;

/**
 * The result of a write request (API-07, API-08, API-10): one line per processed row.
 */
final readonly class ApiWriteResult
{
    /**
     * @param  list<array{sku: string, result: string}>  $items
     */
    public function __construct(public array $items, public int $changed, public bool $complete) {}

    /**
     * @return array<string, mixed>
     */
    public function body(): array
    {
        return ['items' => $this->items] + ($this->complete ? [] : ['rest' => 'not_processed']);
    }
}
