<?php

declare(strict_types=1);

namespace App\Services\Collections;

use App\Services\Collections\Contracts\CollectionScope;
use Illuminate\Database\Eloquent\Builder;

/**
 * Stands in until collections exist: the «Подборки» block and the «Подборка» source render nothing.
 */
final class NullCollectionScope implements CollectionScope
{
    public function apply(Builder $query, int $collectionId): bool
    {
        return false;
    }

    public function orderByDefault(Builder $query, int $collectionId): void {}

    public function url(int $collectionId): ?string
    {
        return null;
    }

    public function tiles(?array $ids, int $limit): array
    {
        return [];
    }

    public function indexUrl(): ?string
    {
        return null;
    }

    public function options(): array
    {
        return [];
    }
}
