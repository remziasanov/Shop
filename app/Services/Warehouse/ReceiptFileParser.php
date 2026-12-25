<?php

declare(strict_types=1);

namespace App\Services\Warehouse;

use App\Exceptions\ImportFileException;
use App\Exceptions\ReceivingException;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Bundles\BundleFeatures;
use App\Services\Export\XlsxBook;
use App\Services\Import\HeaderNormalizer;
use App\Services\Import\ImportReader;
use App\Services\Import\ValueParseException;
use App\Services\Import\ValueParser;
use App\Services\Variants\VariantLabel;
use App\Support\Money;

/**
 * Lines of a receipt from a supplier's file (RC-04), read in the request with {@see ImportReader}: columns «Артикул»,
 * «Количество», «Цена закупки»; up to 2 MB and 500 rows. The article is looked up among the articles of products and
 * variants, then among the barcodes of variants. Cells are read as data, formulas are not evaluated.
 *
 * @phpstan-type Row array{row: int, sku: string, qty_text: string, price_text: string, name: string|null, product_id: int|null,
 *     variant_id: int|null, qty: int|null, price: string|null, error: string|null}
 */
final class ReceiptFileParser
{
    public const MAX_BYTES = 2 * 1024 * 1024;

    public const COLUMNS = ['sku', 'qty', 'price'];

    public function __construct(
        private readonly ImportReader $reader,
        private readonly ValueParser $values,
        private readonly VariantLabel $labels,
    ) {}

    /**
     * @return list<Row>
     *
     * @throws ReceivingException the file is too big, has no columns or too many rows
     * @throws ImportFileException the file cannot be read
     */
    public function parse(string $path): array
    {
        if ((int) filesize($path) > self::MAX_BYTES) {
            throw ReceivingException::make('file_too_big');
        }

        $columns = null;
        $raw = [];

        foreach ($this->reader->open($path) as $number => $cells) {
            if ($columns === null) {
                $columns = $this->columns($cells);

                continue;
            }

            if (count($raw) >= ReceivingService::MAX_LINES) {
                throw ReceivingException::make('file_rows', ['max' => ReceivingService::MAX_LINES]);
            }

            $raw[$number] = [
                'sku' => (string) ($cells[$columns['sku']] ?? ''),
                'qty' => (string) ($cells[$columns['qty']] ?? ''),
                'price' => $columns['price'] === null ? '' : (string) ($cells[$columns['price']] ?? ''),
            ];
        }

        if ($columns === null) {
            throw ReceivingException::make('file_columns');
        }

        $units = $this->units(array_values(array_unique(array_filter(array_column($raw, 'sku'), fn (string $sku): bool => $sku !== ''))));
        $rows = [];

        foreach ($raw as $number => $line) {
            $rows[] = $this->row($number, $line, $units[mb_strtolower($line['sku'])] ?? []);
        }

        return $rows;
    }

    /** The empty file with the three columns. */
    public function template(string $path): void
    {
        $book = new XlsxBook($path);
        $book->sheet(__('receiving.file.sheet'), [1 => 20, 2 => 12, 3 => 16]);
        $book->header($this->headers());
        $book->close();
    }

    /**
     * The rows with errors, with the column «Ошибка»; values that start like a formula are escaped (NF-111).
     *
     * @param  list<Row>  $rows
     */
    public function errors(array $rows, string $path): void
    {
        $book = new XlsxBook($path);
        $book->sheet(__('receiving.file.sheet'), [1 => 20, 2 => 12, 3 => 16, 4 => 50]);
        $book->header([...$this->headers(), __('receiving.file.error')]);

        foreach ($rows as $row) {
            if ($row['error'] !== null) {
                $book->row([$this->escape($row['sku']), $this->escape($row['qty_text']), $this->escape($row['price_text']), $row['error']]);
            }
        }

        $book->close();
    }

    /**
     * @return list<string>
     */
    private function headers(): array
    {
        return array_map(fn (string $column): string => __('receiving.file.columns.'.$column), self::COLUMNS);
    }

    private function escape(string $value): string
    {
        return $value !== '' && str_contains('=+-@', $value[0]) ? "'".$value : $value;
    }

    /**
     * @param  list<string|null>  $header
     * @return array{sku: int, qty: int, price: int|null}
     */
    private function columns(array $header): array
    {
        $found = [];

        foreach ($header as $index => $title) {
            $key = HeaderNormalizer::normalize((string) $title);

            foreach (self::COLUMNS as $column) {
                if ($key === HeaderNormalizer::normalize(__('receiving.file.columns.'.$column))) {
                    $found[$column] ??= $index;
                }
            }
        }

        if (! isset($found['sku'], $found['qty'])) {
            throw ReceivingException::make('file_columns');
        }

        return ['sku' => $found['sku'], 'qty' => $found['qty'], 'price' => $found['price'] ?? null];
    }

    /**
     * Units by the lower-cased article or barcode: a list, so that several matches are seen.
     *
     * @param  list<string>  $skus
     * @return array<string, list<array{product: Product, variant: ProductVariant|null}>>
     */
    private function units(array $skus): array
    {
        $found = [];

        if ($skus === []) {
            return $found;
        }

        // BN-10: a bundle is not a unit of stock: its article is not found.
        foreach (Product::withTrashed()->whereIn('sku', $skus)->tap(fn ($query) => app(BundleFeatures::class)->excludeBundles($query))->get(['id', 'sku', 'name', 'has_variants', 'deleted_at']) as $product) {
            $found[mb_strtolower($product->sku)][] = ['product' => $product, 'variant' => null];
        }

        $variants = ProductVariant::withTrashed()->whereIn('sku', $skus)
            ->with(['product' => fn ($query) => $query->withTrashed()])->get();

        foreach ($variants as $variant) {
            $found[mb_strtolower($variant->sku)][] = ['product' => $variant->stockProduct(), 'variant' => $variant];
        }

        $unknown = array_values(array_filter($skus, fn (string $sku): bool => ! isset($found[mb_strtolower($sku)])));

        if ($unknown !== []) {
            $byBarcode = ProductVariant::query()->whereIn('barcode', $unknown)
                ->with(['product' => fn ($query) => $query->withTrashed()])->get();

            foreach ($byBarcode as $variant) {
                $found[mb_strtolower((string) $variant->barcode)][] = ['product' => $variant->stockProduct(), 'variant' => $variant];
            }
        }

        return $found;
    }

    /**
     * @param  array{sku: string, qty: string, price: string}  $line
     * @param  list<array{product: Product, variant: ProductVariant|null}>  $matches
     * @return Row
     */
    private function row(int $number, array $line, array $matches): array
    {
        $row = [
            'row' => $number, 'sku' => $line['sku'], 'qty_text' => $line['qty'], 'price_text' => $line['price'],
            'name' => null, 'product_id' => null, 'variant_id' => null, 'qty' => null, 'price' => null, 'error' => null,
        ];
        $errors = [];

        if ($line['sku'] === '' || $matches === []) {
            $errors[] = __('receiving.file.errors.not_found');
        } elseif (count($matches) > 1) {
            $errors[] = __('receiving.file.errors.several');
        } else {
            ['product' => $product, 'variant' => $variant] = $matches[0];
            $row['name'] = $product->name;

            if ($product->trashed() || ($variant !== null && $variant->trashed())) {
                $errors[] = __('receiving.file.errors.deleted');
            } elseif ($variant === null && $product->has_variants) {
                $errors[] = __('receiving.file.errors.card');
            } else {
                $row['product_id'] = $product->id;
                $row['variant_id'] = $variant?->id;

                if ($variant !== null) {
                    $row['name'] .= ' ('.($this->labels->for($variant) ?: $variant->sku).')';
                }
            }
        }

        try {
            $qty = $this->values->stock($line['qty']);

            if ($qty === null || $qty < 1 || $qty > ReceivingService::MAX_QTY) {
                $errors[] = __('receiving.file.errors.qty', ['max' => ReceivingService::MAX_QTY]);
            } else {
                $row['qty'] = $qty;
            }
        } catch (ValueParseException) {
            $errors[] = __('receiving.file.errors.qty', ['max' => ReceivingService::MAX_QTY]);
        }

        try {
            $price = $this->values->price($line['price']);
            $row['price'] = $price === null ? null : Money::toRubles($price);
        } catch (ValueParseException) {
            $errors[] = __('receiving.file.errors.price');
        }

        $row['error'] = $errors === [] ? null : implode('; ', $errors);

        return $row;
    }
}
