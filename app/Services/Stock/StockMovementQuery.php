<?php

declare(strict_types=1);

namespace App\Services\Stock;

use App\Models\StockMovement;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * The filters of the stock journal (SJ-12, SJ-13), shared by the tables and the export (SJ-15). The parameters are a
 * plain array, so an export keeps them in its row.
 *
 * @phpstan-type Params array{
 *     preset?: string|null, from?: string|null, until?: string|null, reasons?: list<string>|null,
 *     document_type?: string|null, user_id?: int|string|null, actor?: string|null, change?: string|null,
 *     direction?: string|null, bundle?: string|null, search?: string|null, product_id?: int|string|null, variant_id?: int|string|null,
 * }
 */
final class StockMovementQuery
{
    public const MAX_DAYS = 366;

    public const DEFAULT_PRESET = '7d';

    public const PRESETS = ['today', 'yesterday', '7d', '30d', 'custom'];

    /**
     * The period of the global journal: always set and never longer than 366 days (SJ-13).
     *
     * @param  Params  $params
     * @return array{from: string, until: string} dates `Y-m-d`
     */
    public static function period(array $params): array
    {
        $today = CarbonImmutable::today();
        $preset = (string) ($params['preset'] ?? '');

        [$from, $until] = match ($preset) {
            'today' => [$today, $today],
            'yesterday' => [$today->subDay(), $today->subDay()],
            '30d' => [$today->subDays(29), $today],
            'custom' => [self::date($params['from'] ?? null), self::date($params['until'] ?? null)],
            default => [$today->subDays(6), $today],
        };

        $until ??= $today;
        $from ??= $until->subDays(6);

        if ($from->greaterThan($until)) {
            [$from, $until] = [$until, $from];
        }

        if ($from->diffInDays($until) >= self::MAX_DAYS) {
            $from = $until->subDays(self::MAX_DAYS - 1);
        }

        return ['from' => $from->toDateString(), 'until' => $until->toDateString()];
    }

    /**
     * @param  Builder<StockMovement>  $query
     * @param  Params  $params
     * @return Builder<StockMovement>
     */
    public static function apply(Builder $query, array $params): Builder
    {
        $from = self::date($params['from'] ?? null);
        $until = self::date($params['until'] ?? null);

        $query
            ->when($from !== null, fn (Builder $q) => $q->where('stock_movements.created_at', '>=', $from?->startOfDay()))
            ->when($until !== null, fn (Builder $q) => $q->where('stock_movements.created_at', '<=', $until?->endOfDay()))
            ->when(($params['reasons'] ?? []) !== [], fn (Builder $q) => $q->whereIn('reason', (array) ($params['reasons'] ?? [])))
            ->when(filled($params['document_type'] ?? null), fn (Builder $q) => $q->where('source_type', $params['document_type']))
            ->when(filled($params['user_id'] ?? null), fn (Builder $q) => $q->where('user_id', (int) $params['user_id']))
            ->when(filled($params['bundle'] ?? null), fn (Builder $q) => $q->whereNotNull('bundle_qty'))
            ->when(filled($params['actor'] ?? null), fn (Builder $q) => $q->where('actor', $params['actor']))
            ->when(filled($params['product_id'] ?? null), fn (Builder $q) => $q->where('product_id', (int) $params['product_id']))
            ->when(filled($params['variant_id'] ?? null), fn (Builder $q) => $q->where('variant_id', (int) $params['variant_id']));

        match ($params['change'] ?? null) {
            'stock' => $query->where('stock_delta', '!=', 0),
            'reserve' => $query->where('stock_delta', 0)->where('reserved_delta', '!=', 0),
            default => null,
        };

        match ($params['direction'] ?? null) {
            'down' => $query->where('stock_delta', '<', 0),
            'up' => $query->where('stock_delta', '>', 0),
            default => null,
        };

        $search = trim((string) ($params['search'] ?? ''));

        if ($search !== '') {
            // Both from the beginning of the string: the article of the snapshot or the number of the document.
            $query->where(fn (Builder $q) => $q
                ->whereRaw("sku like ? escape '!'", [self::like($search)])
                ->orWhereRaw("source_number like ? escape '!'", [self::like($search)]));
        }

        return $query;
    }

    /**
     * Whether rows are read by time: a period alone, without a card or a search, which have their own indexes. Ids do
     * not always follow the time (a clock set back, a changed time zone), so the period is never turned into ids.
     *
     * @param  Params  $params
     */
    public static function byTime(array $params): bool
    {
        return self::date($params['from'] ?? null) !== null
            && blank($params['product_id'] ?? null)
            && blank($params['variant_id'] ?? null)
            && trim((string) ($params['search'] ?? '')) === '';
    }

    /**
     * Newest first (SJ-13): by (created_at, id) over its index for a period alone, else by id.
     *
     * @param  Builder<StockMovement>  $query
     * @param  Params  $params
     * @return Builder<StockMovement>
     */
    public static function newestFirst(Builder $query, array $params): Builder
    {
        if (self::byTime($params)) {
            $query->orderByDesc('stock_movements.created_at');
        }

        return $query->orderByDesc('stock_movements.id');
    }

    private static function like(string $search): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
    }

    private static function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->startOfDay();
        } catch (Throwable) {
            return null;
        }
    }
}
