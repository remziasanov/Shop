<?php

declare(strict_types=1);

namespace App\Services\B2b\PriceLists;

use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Services\Export\CustomerOrdersExporter;
use App\Services\Export\XlsxBook;
use Illuminate\Database\Eloquent\Builder;

/**
 * CP-08, CP-09: the workbook of a price list, read in chunks of 500 rows. The staff file has the columns of the import
 * file (and the name), so it can be edited and loaded back; the file of a customer shows the same rows.
 */
final class PriceListExporter
{
    private const CHUNK = 500;

    /**
     * @param  array<string, mixed>  $params  the parameters of the export journal
     */
    public function count(array $params): int
    {
        return PriceListItem::query()->where('price_list_id', (int) ($params['price_list_id'] ?? 0))->count();
    }

    /** Writes the file and returns the number of rows. */
    public function export(int $priceListId, string $path): int
    {
        return $this->exportRows(PriceListItem::query()->where('price_list_id', $priceListId), $path);
    }

    /**
     * @param  Builder<PriceListItem>  $query
     */
    public function exportRows(Builder $query, string $path): int
    {
        $book = new XlsxBook($path);
        $rows = 0;

        try {
            $this->head($book);
            $query
                ->with(['product:id,sku,name', 'variant:id,product_id,sku'])
                ->chunkById(self::CHUNK, function ($items) use ($book, &$rows): void {
                    foreach ($items as $item) {
                        $unit = $item->variant ?? $item->product;

                        if ($unit === null) {
                            continue;
                        }

                        // NF-177: text that looks like a formula gets an apostrophe.
                        $book->row([
                            CustomerOrdersExporter::safeText((string) $unit->sku),
                            (float) $item->price,
                            $item->min_qty,
                            CustomerOrdersExporter::safeText((string) $item->product?->name),
                        ]);
                        $rows++;
                    }
                });
        } finally {
            $book->close();
        }

        return $rows;
    }

    /** CP-08: the sample file of the import. */
    public function sample(string $path): void
    {
        $book = new XlsxBook($path);

        try {
            $this->head($book);
            $book->row(['SKU-001', 1200.0, 1, __('b2b.price_lists.sample.first')]);
            $book->row(['SKU-001', 1100.0, 10, __('b2b.price_lists.sample.tier')]);
        } finally {
            $book->close();
        }
    }

    private function head(XlsxBook $book): void
    {
        $book->sheet(__('b2b.price_lists.sheet'), [1 => 22, 2 => 14, 3 => 16, 4 => 44]);
        $book->header(array_map(fn (string $key): string => __('b2b.price_lists.columns.'.$key), ['sku', 'price', 'qty', 'name']));
    }

    public function fileName(PriceList $list): string
    {
        return 'price-list-'.$list->code.'.xlsx';
    }
}
