<?php

declare(strict_types=1);

use App\Jobs\ProcessImportChunk;
use App\Jobs\ProcessImportPhotos;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ImportFiles;
use Tests\Support\ImportHarness;

/*
 * SJ-03: the labels of the variants for the stock journal are read only when a chunk writes a stock movement, once.
 */

beforeEach(function (): void {
    Storage::fake('local');
    Queue::fake([ProcessImportChunk::class, ProcessImportPhotos::class]);
});

/**
 * Imports the card with two variants and returns the SQL of the processing.
 *
 * @return list<string>
 */
function importVariantStocks(int $red, int $blue): array
{
    $import = ImportHarness::analyzed(ImportFiles::csv([
        ['Артикул', 'Артикул карточки', 'Название', 'Категория', 'Цена', 'Остаток', 'Опция: Цвет'],
        ['LBL', '', 'Футболка', 'Одежда', '1000', '', ''],
        ['LBL-R', 'LBL', '', '', '1000', (string) $red, 'Красный'],
        ['LBL-B', 'LBL', '', '', '1000', (string) $blue, 'Синий'],
    ]));
    DB::flushQueryLog();
    DB::enableQueryLog();
    ImportHarness::run($import);
    DB::disableQueryLog();

    return array_column(DB::getQueryLog(), 'query');
}

/** @param  list<string>  $queries */
function labelQueries(array $queries): int
{
    return count(array_filter($queries, fn (string $sql): bool => str_contains(str_replace(['`', '"'], '', $sql), 'from product_variant_values as pvv')));
}

it('reads no variant labels while no stock changes, and reads them once when it does (SJ-03)', function (): void {
    importVariantStocks(5, 3);

    expect(labelQueries(importVariantStocks(5, 3)))->toBe(0);

    $queries = importVariantStocks(7, 9);
    $labels = DB::table('stock_movements')->whereIn('variant_id', ProductVariant::query()->pluck('id'))->orderByDesc('id')->limit(2)->pluck('variant_label');

    expect(labelQueries($queries))->toBe(1)
        ->and($labels->all())->toEqualCanonicalizing(['Цвет: Красный', 'Цвет: Синий']);
});
