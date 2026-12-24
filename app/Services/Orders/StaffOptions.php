<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Models\User;

/**
 * Staff members as choices of the «Менеджер» filter and field (RP-12).
 */
final class StaffOptions
{
    /** The value of the «Мои» choice. It is stored as such in a saved view and means the signed-in staff member. */
    public const MINE = 'mine';

    /**
     * @return array<int, string> every staff member: deactivated ones keep their old requests
     */
    public static function all(): array
    {
        /** @var array<int, string> $options */
        $options = User::query()->orderBy('name')->orderBy('id')->pluck('name', 'id')->all();

        return $options;
    }

    /**
     * @return array<int, string> those who may be made responsible, plus the current one
     */
    public static function assignable(?int $current = null): array
    {
        /** @var array<int, string> $options */
        $options = User::query()
            ->where(fn ($query) => $query->where('is_active', true)->when($current !== null, fn ($q) => $q->orWhere('id', $current)))
            ->orderBy('name')
            ->orderBy('id')
            ->pluck('name', 'id')
            ->all();

        return $options;
    }
}
