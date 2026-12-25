<?php

declare(strict_types=1);

namespace App\Services\Export;

use App\Models\StockMovement;
use App\Services\Bundles\BundleFeatures;
use App\Services\Stock\StockMovementQuery;
use Illuminate\Database\Eloquent\Builder;

/**
 * SJ-15: the stock journal to .xlsx by the filters of the table. No customer data. A large file is collected in steps:
 * {@see step()} appends a chunk after chunk to a temporary line file, {@see write()} makes the workbook of it, so no
 * queue job runs long.
 *
 * @phpstan-import-type Params from StockMovementQuery
 *
 * @phpstan-type Cursor array{at: string, id: int}
 */
final class StockMovementsExporter
{
    public const MAX_ROWS = 200000;

    public const CHUNK = 1000;

    /**
     * @param  Params  $params
     * @return Builder<StockMovement>
     */
    public function query(array $params): Builder
    {
        return StockMovementQuery::apply(StockMovement::query(), $params);
    }

    /**
     * @param  Params  $params
     */
    public function count(array $params): int
    {
        return $this->query($params)->count();
    }

    /**
     * The whole file at once (small exports).
     *
     * @param  Params  $params
     */
    public function export(array $params, string $path): int
    {
        $lines = $path.'.tmp';
        @unlink($lines);
        $cursor = null;

        do {
            $cursor = $this->step($params, $lines, $cursor, null);
        } while ($cursor !== null);

        try {
            return $this->write($lines, $path);
        } finally {
            @unlink($lines);
        }
    }

    /**
     * Appends the rows after `$cursor` to the line file until the deadline; returns the next cursor, null when done.
     * The oldest row first: by (created_at, id) for a period alone, else by id ({@see StockMovementQuery::byTime()}).
     *
     * @param  Params  $params
     * @param  Cursor|null  $cursor  null: from the beginning
     * @return Cursor|null
     */
    public function step(array $params, string $lines, ?array $cursor, ?float $deadline): ?array
    {
        $byTime = StockMovementQuery::byTime($params);
        $handle = fopen($lines, 'ab');

        try {
            do {
                $rows = $this->query($params)
                    ->when($cursor !== null, fn (Builder $query) => $byTime
                        // The first condition lets the index range start at the cursor.
                        ? $query->where('stock_movements.created_at', '>=', $cursor['at'])
                            ->where(fn (Builder $after) => $after
                                ->where('stock_movements.created_at', '>', $cursor['at'])
                                ->orWhere('stock_movements.id', '>', $cursor['id']))
                        : $query->where('stock_movements.id', '>', $cursor['id']))
                    ->when($byTime, fn (Builder $query) => $query->orderBy('stock_movements.created_at'))
                    ->orderBy('stock_movements.id')
                    ->limit(self::CHUNK)
                    ->with(['product' => fn ($query) => $query->select('id', 'name'), 'user:id,name'])
                    ->get();

                foreach ($rows as $movement) {
                    fwrite($handle, json_encode($this->row($movement), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
                    $cursor = ['at' => $movement->created_at->format('Y-m-d H:i:s'), 'id' => $movement->id];
                }

                if ($rows->count() < self::CHUNK) {
                    return null;
                }
            } while ($deadline === null || microtime(true) < $deadline);

            return $cursor;
        } finally {
            fclose($handle);
        }
    }

    public function write(string $lines, string $path): int
    {
        $book = new XlsxBook($path);
        $count = 0;

        try {
            $book->sheet(__('stock_journal.export.sheet'), [1 => 11, 2 => 8, 3 => 18, 4 => 36, 5 => 24, 6 => 28, 7 => 20, 16 => 40]);
            $book->header(array_map(
                fn (string $column): string => __('stock_journal.export.columns.'.$column),
                [
                    'date', 'time', 'sku', 'product', 'variant', 'reason', 'document', 'before', 'delta', 'after', 'reserved_before', 'reserved_after', 'available', 'user', 'actor', 'comment',
                    // BN-36: only once a bundle exists.
                    ...(app(BundleFeatures::class)->used() ? ['bundle_qty', 'bundle_skus'] : []),
                ],
            ));

            if (is_file($lines)) {
                $handle = fopen($lines, 'rb');

                while (($line = fgets($handle)) !== false) {
                    $book->row(json_decode($line, true, 512, JSON_THROW_ON_ERROR));
                    $count++;
                }

                fclose($handle);
            }
        } finally {
            $book->close();
        }

        return $count;
    }

    /**
     * @return list<string|int|null>
     */
    private function row(StockMovement $movement): array
    {
        return [
            $movement->created_at->format('d.m.Y'),
            $movement->created_at->format('H:i'),
            $this->escape($movement->sku),
            $this->escape($movement->product?->name),
            $this->escape($movement->variant_label),
            $movement->reason->label(),
            $movement->documentTitle(),
            $movement->stock_before,
            $movement->stock_delta,
            $movement->stock_after,
            $movement->reserved_before,
            $movement->reserved_after,
            $movement->availableAfter(),
            $this->escape($movement->user?->name),
            $movement->actor->label(),
            $this->escape($movement->comment),
            ...(app(BundleFeatures::class)->used() ? [$movement->bundle_qty, $this->escape($movement->bundle_skus)] : []),
        ];
    }

    /** NF-111: a value that starts like a formula is shown as text also after a copy into another file. */
    private function escape(?string $value): ?string
    {
        return $value !== null && $value !== '' && str_contains('=+-@', $value[0]) ? "'".$value : $value;
    }
}
