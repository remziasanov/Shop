<?php

declare(strict_types=1);

namespace App\Services\Integrations\Exchange;

use App\Enums\ProductKind;
use App\Models\Import;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Settings\IntegrationSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;

/**
 * IX-06: the safeguards «а»–«д», checked on the result of the analysis before the first write. A «unit» is a product
 * without variants that is not a bundle, or a variant.
 */
final class ExchangeSafeguards
{
    private const BATCH = 500;

    public function __construct(private readonly ExchangeOpenOrders $orders) {}

    /**
     * @return array{code: string, params: array<string, int|string>}|null null when the file may be applied
     */
    public function evaluate(Import $import): ?array
    {
        $settings = app(IntegrationSettings::class);
        $exchange = $import->analysis['exchange'] ?? [];
        $rows = $import->rows_total;

        if ($rows === 0) {
            return ['code' => 'no_rows', 'params' => []];
        }

        if (($exchange['missing'] ?? []) !== []) {
            return ['code' => 'columns_changed', 'params' => ['columns' => implode(', ', $exchange['missing'])]];
        }

        $errors = (int) ($import->analysis['summary']['errors'] ?? 0);

        if ($errors * 100 > $settings->exchange_max_error_percent * $rows) {
            return ['code' => 'too_many_errors', 'params' => ['errors' => $errors, 'rows' => $rows, 'limit' => $settings->exchange_max_error_percent]];
        }

        $zeroMissing = (bool) ($exchange['zero_missing'] ?? false);
        [$stocks, $named] = $this->fileUnits($import);
        $stocked = $this->count(fn (Builder $query) => $query->where('stock_qty', '>', 0));

        if ($stocked > 0) {
            $zeroed = $this->zeroed($import, $stocks);

            if ($zeroMissing) {
                $zeroed += $stocked - $this->named($named, fn (Builder $query) => $query->where('stock_qty', '>', 0));
            }

            if ($zeroed * 100 > $settings->exchange_max_zero_percent * $stocked) {
                return ['code' => 'too_many_zeros', 'params' => ['zeroed' => $zeroed, 'units' => $stocked, 'limit' => $settings->exchange_max_zero_percent]];
            }
        }

        if ($zeroMissing) {
            $tracked = $this->count(fn (Builder $query) => $query->whereNotNull('stock_qty'));
            $present = $this->named($named, fn (Builder $query) => $query->whereNotNull('stock_qty'));

            if ($present * 2 < $tracked) {
                return ['code' => 'too_few_units', 'params' => ['present' => $present, 'units' => $tracked]];
            }
        }

        return null;
    }

    /**
     * The staged rows: the new stock of the units whose row would be applied, and every article the file names. Keys
     * are lower-cased; the articles as written serve the queries (SQLite compares them exactly).
     *
     * @return array{0: array<string, array{sku: string, stock: int}>, 1: array<string, string>}
     */
    private function fileUnits(Import $import): array
    {
        $stocks = [];
        $named = [];
        $path = $import->staging_path === null ? null : Storage::disk('local')->path($import->staging_path);
        $handle = $path !== null && is_file($path) ? fopen($path, 'rb') : false;

        if ($handle === false) {
            return [[], []];
        }

        try {
            while (($line = fgets($handle)) !== false) {
                $row = json_decode($line, true);
                $written = (string) ($row['values']['sku'] ?? '');
                $sku = mb_strtolower($written, 'UTF-8');

                if ($sku === '') {
                    continue;
                }

                $named[$sku] = $written;
                $stock = $row['values']['stock'] ?? null;

                if (is_int($stock) && ($row['errors'] ?? []) === [] && empty($row['skip'])) {
                    $stocks[$sku] = ['sku' => $written, 'stock' => $stock];
                }
            }
        } finally {
            fclose($handle);
        }

        return [$stocks, $named];
    }

    /**
     * Units with stock now that the file would leave at zero.
     *
     * @param  array<string, array{sku: string, stock: int}>  $stocks
     */
    private function zeroed(Import $import, array $stocks): int
    {
        $open = $this->orders->quantities($import, array_column($stocks, 'sku'));
        $zero = [];

        foreach ($stocks as $sku => $row) {
            if ($row['stock'] - ($open[$sku] ?? 0) <= 0) {
                $zero[$sku] = $row['sku'];
            }
        }

        return $this->named($zero, fn (Builder $query) => $query->where('stock_qty', '>', 0));
    }

    /**
     * @param  callable(Builder<covariant \Illuminate\Database\Eloquent\Model>): mixed  $condition
     */
    private function count(callable $condition): int
    {
        return $this->units($condition)[0]->count() + $this->units($condition)[1]->count();
    }

    /**
     * How many of the units that meet the condition the articles name.
     *
     * @param  array<array-key, string>  $skus
     * @param  callable(Builder<covariant \Illuminate\Database\Eloquent\Model>): mixed  $condition
     */
    private function named(array $skus, callable $condition): int
    {
        $count = 0;

        foreach (array_chunk(array_values($skus), self::BATCH) as $chunk) {
            foreach ($this->units($condition) as $query) {
                $count += $query->whereIn('sku', $chunk)->count();
            }
        }

        return $count;
    }

    /**
     * @param  callable(Builder<covariant \Illuminate\Database\Eloquent\Model>): mixed  $condition
     * @return array{0: Builder<Product>, 1: Builder<ProductVariant>}
     */
    private function units(callable $condition): array
    {
        $products = Product::query()->where('has_variants', false)->where('kind', '!=', ProductKind::Bundle->value);
        $variants = ProductVariant::query()->whereHas('product');
        $condition($products);
        $condition($variants);

        return [$products, $variants];
    }
}
