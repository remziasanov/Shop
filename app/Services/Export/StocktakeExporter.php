<?php

declare(strict_types=1);

namespace App\Services\Export;

use App\Models\Stocktake;
use App\Models\StocktakeItem;
use App\Services\Warehouse\StocktakeReport;

/**
 * The files of a stocktake: the discrepancy report (IV-08) and the list to count by (IV-07). Text cells are written as
 * strings, so a value starting with «=» is never a formula (NF-111).
 */
final class StocktakeExporter
{
    public function __construct(private readonly StocktakeReport $report) {}

    /**
     * @param  array<string, mixed>  $params  `stocktake_id`
     */
    public function count(array $params): int
    {
        return StocktakeItem::query()->where('stocktake_id', (int) ($params['stocktake_id'] ?? 0))->count();
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function export(array $params, string $path): int
    {
        $stocktake = Stocktake::query()->findOrFail((int) ($params['stocktake_id'] ?? 0));
        $book = new XlsxBook($path);
        $written = 0;

        try {
            foreach (StocktakeReport::TABS as $tab) {
                $book->sheet(__('stocktaking.report.tabs.'.$tab), [1 => 18, 2 => 45, 3 => 30]);

                if ($tab === StocktakeReport::TAB_ISSUES) {
                    $book->header(array_map(fn (string $key): string => __('stocktaking.file.'.$key), ['sku', 'name', 'issue', 'expected', 'fact']));
                } else {
                    $book->header(array_map(fn (string $key): string => __('stocktaking.file.'.$key), [
                        'sku', 'name', 'variant', 'book', 'in_orders', 'expected', 'fact', 'difference', 'amount',
                    ]));
                }

                $this->report->withCost($this->report->query($stocktake, $tab))
                    ->chunkById(StocktakeReport::CHUNK, function ($items) use ($book, $stocktake, $tab, &$written): void {
                        foreach ($items as $item) {
                            /** @var StocktakeItem $item */
                            if ($tab === StocktakeReport::TAB_ISSUES) {
                                $book->row([$item->sku, $item->name, __('stocktaking.issues.'.$item->issue), $this->report->expected($item), $item->counted_qty]);
                            } else {
                                $difference = $this->report->difference($stocktake, $item);
                                $cost = $this->report->cost($item);

                                $book->row([
                                    $item->sku,
                                    $this->report->isGone($stocktake, $item) ? $item->name.' ('.__('stocktaking.report.gone').')' : $item->name,
                                    $item->variant_label,
                                    $item->book_qty,
                                    $item->in_orders_qty,
                                    $this->report->expected($item),
                                    $item->counted_qty,
                                    $difference,
                                    $book->money($difference === null || $cost === null ? null : $difference * $cost),
                                ]);
                            }

                            $written++;
                        }
                    });
            }
        } finally {
            $book->close();
        }

        return $written;
    }

    /**
     * IV-07 «Скачать список»: the units of the document with an empty «Факт». A blind count has no book figures.
     */
    public function countList(Stocktake $stocktake, string $path, bool $withBook): int
    {
        $book = new XlsxBook($path);
        $rows = 0;

        try {
            $book->sheet(__('stocktaking.file.sheet'), [1 => 18, 2 => 45, 3 => 30, 4 => 18]);
            $columns = ['sku', 'name', 'variant', 'barcode', ...($withBook ? ['book', 'in_orders'] : []), 'fact'];
            $book->header(array_map(fn (string $key): string => __('stocktaking.file.'.$key), $columns));

            $stocktake->items()->whereNotNull('book_qty')->with('variant:id,barcode')
                ->chunkById(StocktakeReport::CHUNK, function ($items) use ($book, $withBook, &$rows): void {
                    foreach ($items as $item) {
                        /** @var StocktakeItem $item */
                        $book->row([
                            $item->sku,
                            $item->name,
                            $item->variant_label,
                            $item->variant?->barcode,
                            ...($withBook ? [$item->book_qty, $item->in_orders_qty] : []),
                            null,
                        ]);
                        $rows++;
                    }
                });
        } finally {
            $book->close();
        }

        return $rows;
    }
}
