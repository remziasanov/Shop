<?php

declare(strict_types=1);

namespace App\Services\Warehouse;

use App\Filament\Resources\Products\ProductResource;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use App\Services\Notifications\HtmlEscaper;
use App\Services\Variants\VariantLabel;

/**
 * LS-06: the daily «low stock» digest. «Out in the last day»: units with nothing available that have a journal row of
 * the last 24 hours with less stock or more reserve. «Low»: every unit of LS-03, the least available first. At most 30
 * lines in all; no purchase prices and no customer data.
 *
 * @phpstan-type Line array{name: string, variant: string, sku: string, available: int, threshold: int}
 * @phpstan-type Digest array{out_count: int, low_count: int, out: list<Line>, low: list<Line>, url: string}
 */
final class LowStockDigest
{
    public const MAX_LINES = 30;

    /** A build longer than this is sent as figures only (NF-108). */
    public const BUDGET_SECONDS = 20;

    private const CHUNK = 1000;

    public function __construct(
        private readonly LowStockQuery $query,
        private readonly VariantLabel $labels,
    ) {}

    /**
     * @return Digest
     */
    public function build(?float $deadline = null): array
    {
        $deadline ??= microtime(true) + self::BUDGET_SECONDS;
        $counts = $this->query->counts();
        [$outCount, $out] = $this->soldOut($deadline);
        $low = [];

        if (microtime(true) < $deadline) {
            $low = $this->query->units()
                ->where('available', '>', 0)->whereColumn('available', '<=', 'threshold')
                ->orderBy('available')->orderBy('sku')
                ->limit(self::MAX_LINES)->get()->all();
        } else {
            $out = [];
        }

        // 30 lines in all: what ran out comes first.
        $low = array_slice($low, 0, max(self::MAX_LINES - count($out), 0));
        $labels = $this->variantLabels([...$out, ...$low]);
        $line = fn (object $row): array => [
            'name' => (string) $row->name,
            'variant' => $row->variant_id === null ? '' : ($labels[(int) $row->variant_id] ?? ''),
            'sku' => (string) $row->sku,
            'available' => (int) $row->available,
            'threshold' => (int) $row->threshold,
        ];

        return [
            'out_count' => $outCount,
            'low_count' => $counts['low'],
            'out' => array_map($line, $out),
            'low' => array_map($line, $low),
            'url' => ProductResource::getUrl('index', ['filters' => ['stock' => ['value' => 'reorder']]], panel: 'admin'),
        ];
    }

    /**
     * @param  Digest  $digest
     */
    public function isEmpty(array $digest): bool
    {
        return $digest['out_count'] === 0 && $digest['low_count'] === 0;
    }

    /**
     * The Telegram message (`parse_mode=HTML`), at most 4096 characters: lines are dropped into «and N more».
     *
     * @param  Digest  $digest
     */
    public function telegramHtml(array $digest): string
    {
        $limit = count($digest['out']) + count($digest['low']);

        do {
            $html = $this->render($digest, $limit);
            $limit--;
        } while (mb_strlen($html) > 4096 && $limit >= 0);

        return $html;
    }

    /**
     * @param  Digest  $digest
     */
    private function render(array $digest, int $limit): string
    {
        $lines = ['<b>'.HtmlEscaper::e(__('warehouse.digest.title')).'</b>'];
        $shown = 0;

        foreach (['out', 'low'] as $part) {
            $lines[] = '';
            $lines[] = '<b>'.HtmlEscaper::e(__('warehouse.digest.'.$part, ['count' => $digest[$part.'_count']])).'</b>';

            foreach (array_slice($digest[$part], 0, max($limit - $shown, 0)) as $row) {
                $lines[] = HtmlEscaper::e(self::lineText($row));
                $shown++;
            }
        }

        $more = $digest['out_count'] + $digest['low_count'] - $shown;

        if ($more > 0) {
            $lines[] = HtmlEscaper::e(__('warehouse.digest.more', ['count' => $more]));
        }

        $lines[] = '';
        $lines[] = '<a href="'.HtmlEscaper::e($digest['url']).'">'.HtmlEscaper::e(__('warehouse.digest.open')).'</a>';

        return implode("\n", $lines);
    }

    /**
     * @param  Line  $line
     */
    public static function lineText(array $line): string
    {
        $name = mb_strimwidth($line['name'], 0, 80, '…');
        $variant = $line['variant'] === '' ? '' : ' ('.mb_strimwidth($line['variant'], 0, 60, '…').')';

        return __('warehouse.digest.line', [
            'name' => $name.$variant,
            'sku' => $line['sku'],
            'available' => max($line['available'], 0),
            'threshold' => $line['threshold'],
        ]);
    }

    /**
     * «Out in the last day»: the units named by the journal of the last 24 hours, then their figures, in chunks.
     *
     * @return array{int, list<object>} how many in all and the first of them
     */
    private function soldOut(float $deadline): array
    {
        $moved = [];
        $cards = [];

        StockMovement::query()
            ->where('created_at', '>=', now()->subDay())
            ->where(fn ($query) => $query->where('stock_delta', '<', 0)->orWhere('reserved_delta', '>', 0))
            ->whereNotNull('product_id')
            ->toBase()
            ->chunkById(self::CHUNK, function ($rows) use (&$moved, &$cards): void {
                foreach ($rows as $row) {
                    // A row of a variant that is gone says nothing about the card (`is_variant_row`, not the empty id).
                    if (($row->is_variant_row ?? false) && $row->variant_id === null) {
                        continue;
                    }

                    $moved[$row->product_id.':'.($row->variant_id ?? 0)] = true;
                    $cards[$row->product_id] = true;
                }
            });

        $count = 0;
        $found = [];

        foreach (array_chunk(array_keys($cards), self::CHUNK) as $chunk) {
            foreach ($this->query->units($chunk)->where('available', '<=', 0)->orderBy('sku')->get() as $unit) {
                if (isset($moved[$unit->product_id.':'.($unit->variant_id ?? 0)])) {
                    $count++;

                    if (count($found) < self::MAX_LINES) {
                        $found[] = $unit;
                    }
                }
            }

            if (microtime(true) >= $deadline) {
                break;
            }
        }

        return [$count, $found];
    }

    /**
     * @param  list<object>  $rows
     * @return array<int, string>
     */
    private function variantLabels(array $rows): array
    {
        $ids = array_values(array_filter(array_map(fn (object $row): ?int => $row->variant_id === null ? null : (int) $row->variant_id, $rows)));

        return $ids === [] ? [] : $this->labels->forMany(ProductVariant::query()->whereIn('id', $ids)->get(['id', 'product_id']));
    }
}
