<?php

declare(strict_types=1);

namespace App\Services\Stock;

use App\Models\StockMovement;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The filters of the stock journal (SJ-12, SJ-13), shared by the tables and the export (SJ-15). The parameters are a
 * plain array, so an export keeps them in its row.
 *
 * @phpstan-type Params array{
 *     preset?: string|null, from?: string|null, until?: string|null, reasons?: list<string>|null,
 *     document_type?: string|null, user_id?: int|string|null, actor?: string|null, change?: string|null,
 *     direction?: string|null, search?: string|null, product_id?: int|string|null, variant_id?: int|string|null,
 * }
 */
final class StockMovementQuery
{
    public const MAX_DAYS = 366;

    public const DEFAULT_PRESET = '7d';

    private const ID_MARGIN = 1000;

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

        // A card or a search has its own index; otherwise the period is turned into a range of ids (see below).
        if ($search === '' && blank($params['product_id'] ?? null) && blank($params['variant_id'] ?? null)) {
            self::boundIds($query, $from, $until);
        }

        if ($search !== '') {
            // Both from the beginning of the string: the article of the snapshot or the number of the document.
            $query->where(fn (Builder $q) => $q
                ->whereRaw("sku like ? escape '!'", [self::like($search)])
                ->orWhereRaw("source_number like ? escape '!'", [self::like($search)]));
        }

        return $query;
    }

    /**
     * The list is sorted by id and limited, so MySQL walks the primary key from the newest row: for an old period that
     * is most of the journal. Ids follow the time closely (rows written in parallel differ by little), so the ids at the
     * edges of the period, one query over the (created_at, id) index, narrow the walk.
     *
     * @param  Builder<StockMovement>  $query
     */
    private static function boundIds(Builder $query, ?CarbonImmutable $from, ?CarbonImmutable $until): void
    {
        if ($from === null || $until === null) {
            return;
        }

        $edges = DB::query()->selectRaw(
            '(select id from stock_movements where created_at >= ? order by created_at, id limit 1) as first_id,'
            .' (select id from stock_movements where created_at <= ? order by created_at desc, id desc limit 1) as last_id',
            [$from->startOfDay()->toDateTimeString(), $until->endOfDay()->toDateTimeString()],
        )->first();

        if ($edges?->first_id === null || $edges->last_id === null) {
            return;
        }

        $query->whereBetween('stock_movements.id', [
            max((int) $edges->first_id - self::ID_MARGIN, 0),
            (int) $edges->last_id + self::ID_MARGIN,
        ]);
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
