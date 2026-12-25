<?php

declare(strict_types=1);

namespace App\Filament\Resources\StockMovements\Concerns;

use App\Services\Stock\StockMovementQuery;

/**
 * The state of the journal filters and of the search box as the parameters of {@see StockMovementQuery}.
 */
trait HasMovementParams
{
    /**
     * @return array<string, mixed>
     */
    public function movementParams(): array
    {
        $filters = $this->tableFilters ?? [];
        $value = fn (string $name): mixed => $filters[$name]['value'] ?? null;

        return array_filter([
            'reasons' => array_values(array_filter((array) ($filters['reason']['values'] ?? []))),
            'document_type' => $value('source_type'),
            'user_id' => $value('user_id'),
            'actor' => $value('actor'),
            'change' => $value('change'),
            'direction' => $value('direction'),
            'bundle' => $value('bundle'),
            'variant_id' => $value('variant_id') ?? ($filters['unit']['variant_id'] ?? null),
            'product_id' => $filters['unit']['product_id'] ?? null,
            'search' => $this->tableSearch ?: null,
        ], fn (mixed $item): bool => filled($item));
    }
}
