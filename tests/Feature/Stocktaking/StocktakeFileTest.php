<?php

declare(strict_types=1);

use App\Enums\ExportStatus;
use App\Enums\ExportType;
use App\Enums\StocktakeStatus;
use App\Jobs\ExportStocktake;
use App\Jobs\ProcessStocktakeFile;
use App\Models\Category;
use App\Models\Export;
use App\Models\Product;
use App\Models\User;
use App\Services\Export\ExportManager;
use App\Services\Export\StocktakeExporter;
use App\Services\Export\XlsxBook;
use App\Services\Import\ImportReader;
use App\Services\System\Cleanup;
use App\Services\Warehouse\StocktakeException;
use App\Services\Warehouse\StocktakeFileReader;
use App\Services\Warehouse\StocktakeReport;
use App\Services\Warehouse\StocktakeService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('local');
    sales(['stock_tracking' => true, 'allow_backorder' => false]);
    $this->admin = User::factory()->admin()->create();
    stocktaking();
});

afterEach(function (): void {
    foreach (tempFiles() as $file) {
        @unlink($file);
    }
});

/**
 * A temporary file of this test; without a path, everything created so far.
 *
 * @return ($suffix is null ? list<string> : string)
 */
function tempFiles(?string $suffix = null): array|string
{
    static $files = [];

    if ($suffix === null) {
        [$created, $files] = [$files, []];

        return $created;
    }

    $path = (string) tempnam(sys_get_temp_dir(), 'stocktake-test');

    if ($suffix !== '') {
        rename($path, $path .= $suffix);
    }

    return $files[] = $path;
}

/**
 * @param  list<list<string|int|null>>  $rows
 */
function factFile(array $rows, string $extension = 'xlsx'): string
{
    $path = tempFiles('.'.$extension);

    if ($extension === 'csv') {
        $handle = fopen($path, 'wb');
        fputcsv($handle, ['Артикул', 'Факт'], ';', '"', '');

        foreach ($rows as $row) {
            fputcsv($handle, $row, ';', '"', '');
        }

        fclose($handle);

        return $path;
    }

    $book = new XlsxBook($path);
    $book->sheet('Пересчёт');
    $book->header(['Артикул', 'Товар', 'Факт']);

    foreach ($rows as $row) {
        $book->row([$row[0], 'x', $row[1]]);
    }

    $book->close();

    return $path;
}

it('reads the facts, reports every bad row and takes the last duplicate (IV-07)', function (string $extension): void {
    $a = sellable(['sku' => 'A-1', 'stock_qty' => 5]);
    $b = sellable(['sku' => 'B-1', 'stock_qty' => 5]);
    $c = sellable(['sku' => 'C-1', 'stock_qty' => 5]);
    $d = sellable(['sku' => 'D-1', 'stock_qty' => null]);
    $size = optionWith('Размер', ['S']);
    $card = variantCard(['sku' => 'CARD'], $size);
    $variant = variantOf($card, [$size->values[0]], ['sku' => 'CARD-S', 'stock_qty' => 4]);
    $stocktake = startStocktake($this->admin);
    count_($stocktake, $c, 9, $this->admin);

    app(StocktakeService::class)->attachFile($stocktake, factFile([
        ['A-1', '7'], ['B-1', '-2'], ['C-1', ''], ['CARD', '1'], ['CARD-S', '1'], ['NOPE', '3'], ['D-1', '1'], ['CARD-S', '2'],
    ], $extension), 'fact.'.$extension, $this->admin);

    $stocktake->refresh();

    expect($stocktake->status)->toBe(StocktakeStatus::Draft)
        ->and(stocktakeLine($stocktake, $a)->counted_qty)->toBe(7)
        ->and(stocktakeLine($stocktake, $a)->issue)->toBeNull()
        ->and(stocktakeLine($stocktake, $b)->counted_qty)->toBeNull()
        ->and(stocktakeLine($stocktake, $b)->issue)->toBe(StocktakeFileReader::ISSUE_BAD_QTY)
        // An empty «Факт» changes nothing.
        ->and(stocktakeLine($stocktake, $c)->counted_qty)->toBe(9)
        ->and(stocktakeLine($stocktake, $variant)->counted_qty)->toBe(2)
        ->and(stocktakeLine($stocktake, $variant)->issue)->toBe(StocktakeFileReader::ISSUE_DUPLICATE)
        ->and($stocktake->lines_counted)->toBe(3);

    $problems = $stocktake->items()->whereNull('book_qty')->orderBy('id')->get(['sku', 'issue'])->map(fn ($row): array => [$row->sku, $row->issue])->all();

    expect($problems)->toBe([['CARD', 'card_with_variants'], ['NOPE', 'not_found'], ['D-1', 'untracked']])
        ->and(app(StocktakeReport::class)->query($stocktake, StocktakeReport::TAB_ISSUES)->count())->toBe(5);

    // A second upload replaces the facts of its rows and the problem rows.
    app(StocktakeService::class)->attachFile($stocktake, factFile([['B-1', '6']], $extension), 'again.'.$extension, $this->admin);

    expect(stocktakeLine($stocktake, $b)->counted_qty)->toBe(6)
        ->and(stocktakeLine($stocktake, $a)->counted_qty)->toBe(7)
        ->and($stocktake->items()->whereNotNull('issue')->count())->toBe(0);
})->with(['xlsx', 'csv']);

it('creates lines from the file only in the file scope (IV-02, IV-07)', function (): void {
    $a = sellable(['sku' => 'A-1', 'stock_qty' => 5]);
    sellable(['sku' => 'B-1', 'stock_qty' => 5]);
    takingOrder($a, 2);
    $stocktake = startStocktake($this->admin, ['scope' => 'file']);

    expect($stocktake->items()->count())->toBe(0);

    app(StocktakeService::class)->attachFile($stocktake, factFile([['A-1', '6']]), 'f.xlsx', $this->admin);
    $line = stocktakeLine($stocktake, $a);

    expect([$line->book_qty, $line->in_orders_qty, $line->counted_qty])->toBe([3, 2, 6])
        ->and($stocktake->fresh()->lines_total)->toBe(1)
        ->and($stocktake->items()->count())->toBe(1);
});

it('marks a unit outside the scope and does not post it (IV-07)', function (): void {
    $inside = sellable(['sku' => 'IN-1', 'stock_qty' => 5]);
    $outside = sellable(['sku' => 'OUT-1', 'stock_qty' => 5]);
    $stocktake = startStocktake($this->admin, ['scope' => 'categories', 'category_ids' => [$inside->category_id]]);

    app(StocktakeService::class)->attachFile($stocktake, factFile([['OUT-1', '1'], ['IN-1', '4']]), 'f.xlsx', $this->admin);
    app(StocktakeService::class)->post($stocktake, $this->admin);

    expect($outside->fresh()->stock_qty)->toBe(5)
        ->and($inside->fresh()->stock_qty)->toBe(4)
        ->and($stocktake->items()->whereNull('book_qty')->sole()->issue)->toBe('out_of_scope');
});

it('reads a long file in chunks and continues a stopped run, duplicates across chunks included (IV-07)', function (): void {
    Queue::fake();
    $category = Category::factory()->create();
    $now = now();
    $rows = [];
    $file = [];

    for ($i = 1; $i <= 1200; $i++) {
        $rows[] = ['category_id' => $category->id, 'sku' => 'L-'.$i, 'name' => 'Товар '.$i, 'slug' => 'l-'.$i, 'base_price' => '10.00', 'final_price' => '10.00', 'stock_qty' => 1, 'search_text' => '', 'created_at' => $now, 'updated_at' => $now];
        $file[] = ['L-'.$i, '3'];
    }

    DB::table('products')->insert($rows);
    $file[] = ['L-1', '8'];
    $stocktake = startStocktake($this->admin);
    app(StocktakeService::class)->attachFile($stocktake, factFile($file, 'csv'), 'long.csv', $this->admin);

    Queue::assertPushed(ProcessStocktakeFile::class);
    expect($stocktake->fresh()->progress_total)->toBe(1201)
        ->and(fn () => count_($stocktake, Product::query()->first(), 1, $this->admin))->toThrow(StocktakeException::class)
        // One chunk, then the deadline is over.
        ->and(app(StocktakeFileReader::class)->step($stocktake->id, microtime(true) - 1))->toBeFalse()
        ->and($stocktake->fresh()->progress_done)->toBe(500);

    (new ProcessStocktakeFile($stocktake->id))->handle(app(StocktakeFileReader::class));
    $stocktake->refresh();

    expect($stocktake->status)->toBe(StocktakeStatus::Draft)
        ->and($stocktake->lines_counted)->toBe(1200)
        ->and($stocktake->items()->where('counted_qty', 3)->count())->toBe(1199)
        ->and($stocktake->items()->where('sku', 'L-1')->value('issue'))->toBe('duplicate')
        ->and($stocktake->items()->where('sku', 'L-1')->value('counted_qty'))->toBe(8)
        ->and($stocktake->items()->where('issue', StocktakeFileReader::SEEN)->count())->toBe(0);
});

it('refuses files that are not what they claim or lack the columns (IV-07, NF-111)', function (): void {
    sellable();
    $stocktake = startStocktake($this->admin);
    $service = app(StocktakeService::class);
    $binary = tempFiles('');
    file_put_contents($binary, "\x89PNG\0\0\0garbage");
    $text = tempFiles('');
    file_put_contents($text, "a;b\n1;2\n");
    $empty = tempFiles('');
    file_put_contents($empty, "Артикул;Факт\n");

    foreach ([[$binary, 'a.csv'], [$binary, 'a.xlsx'], [$text, 'a.csv'], [$empty, 'a.csv'], [factFile([]), 'a.pdf']] as [$path, $name]) {
        expect(fn () => $service->attachFile($stocktake, $path, $name, $this->admin))->toThrow(StocktakeException::class);
    }

    expect($stocktake->fresh()->status)->toBe(StocktakeStatus::Draft)->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('offers a list without book figures for a blind count (IV-07)', function (): void {
    sellable(['sku' => 'A-1', 'stock_qty' => 5]);
    $stocktake = startStocktake($this->admin, ['hide_book_qty' => true]);
    $path = tempFiles('.xlsx');
    app(StocktakeExporter::class)->countList($stocktake, $path, false);
    $rows = iterator_to_array(app(ImportReader::class)->open($path), false);

    expect($rows[0])->toBe(['Артикул', 'Товар', 'Модификация', 'Штрихкод', 'Факт'])
        ->and($rows[1][0])->toBe('A-1')
        ->and($rows[1])->toHaveCount(2);

    app(StocktakeExporter::class)->countList($stocktake, $path, true);
    $rows = iterator_to_array(app(ImportReader::class)->open($path), false);

    expect($rows[0])->toBe(['Артикул', 'Товар', 'Модификация', 'Штрихкод', 'Учётный остаток', 'В заказах', 'Факт']);

    // The downloaded list can be uploaded back.
    app(StocktakeService::class)->attachFile($stocktake, $path, 'list.xlsx', $this->admin);
    expect($stocktake->fresh()->status)->toBe(StocktakeStatus::Draft);
});

it('exports the discrepancy report at once when small, through the journal of exports (IV-08)', function (): void {
    $a = sellable(['sku' => '=A1', 'stock_qty' => 5, 'cost_price' => '10.50']);
    $b = sellable(['sku' => 'B-1', 'stock_qty' => 5]);
    $stocktake = startStocktake($this->admin);
    count_($stocktake, $a, 3, $this->admin);
    count_($stocktake, $b, 5, $this->admin);

    $export = app(ExportManager::class)->request(ExportType::Stocktake, ['stocktake_id' => $stocktake->id], $this->admin);

    expect($export->status)->toBe(ExportStatus::Completed)->and($export->rows)->toBe(2);
    $rows = iterator_to_array(app(ImportReader::class)->open(Storage::disk('local')->path($export->file_path)), false);

    // NF-111: the article is written as a text cell, never as a formula (the reader itself would compute a formula).
    $zip = new ZipArchive;
    $zip->open(Storage::disk('local')->path($export->file_path));

    expect((string) $zip->getFromName('xl/worksheets/sheet1.xml'))->toContain('<t>=A1</t>')->not->toContain('<f>')
        ->and($rows[1][7])->toBe('-2')->and($rows[1][8])->toBe('-21');

    $this->actingAs($this->admin)->get(route('admin.exports.download', $export))->assertOk();
});

it('keeps the report of a blind count from those who only count, and from those without the right (IV-06, IV-08)', function (): void {
    sellable(['stock_qty' => 5]);
    $counter = staffWith(['stocktakes.view', 'stocktakes.create', 'stocktakes.update', 'exports.view']);
    $stocktake = startStocktake($counter, ['hide_book_qty' => true]);
    $manager = app(ExportManager::class);

    expect(fn () => $manager->request(ExportType::Stocktake, ['stocktake_id' => $stocktake->id], $counter))->toThrow(AuthorizationException::class)
        ->and(fn () => $manager->request(ExportType::Stocktake, ['stocktake_id' => $stocktake->id], staffWith([])))->toThrow(AuthorizationException::class);

    $export = $manager->request(ExportType::Stocktake, ['stocktake_id' => $stocktake->id], $this->admin);
    Export::query()->whereKey($export->id)->update(['user_id' => $counter->id]);

    $this->actingAs($counter)->get(route('admin.exports.download', $export))->assertForbidden();
});

it('queues the report above 2000 rows (IV-08)', function (): void {
    Queue::fake();
    sellable();
    $stocktake = startStocktake($this->admin);
    DB::table('stocktake_items')->insert(array_map(fn (int $i): array => ['stocktake_id' => $stocktake->id, 'sku' => 'N-'.$i, 'issue' => 'not_found'], range(1, 2000)));

    $export = app(ExportManager::class)->request(ExportType::Stocktake, ['stocktake_id' => $stocktake->id], $this->admin);

    Queue::assertPushed(ExportStocktake::class);
    expect($export->status)->toBe(ExportStatus::Queued);
});

it('removes stocktake files after 30 days and folders of deleted stocktakes (IV-07, NF-108)', function (): void {
    sellable(['sku' => 'A-1']);
    $stocktake = startStocktake($this->admin);
    app(StocktakeService::class)->attachFile($stocktake, factFile([['A-1', '1']]), 'f.xlsx', $this->admin);
    $path = $stocktake->fresh()->file_path;
    Storage::disk('local')->put('stocktakes/999999/x.csv', 'x');

    app(Cleanup::class)->run(microtime(true) + 60);
    Storage::disk('local')->assertExists($path);

    $this->travel(31)->days();
    app(Cleanup::class)->run(microtime(true) + 60);

    Storage::disk('local')->assertMissing($path);
    Storage::disk('local')->assertMissing('stocktakes/999999/x.csv');
    expect($stocktake->fresh()->file_path)->toBeNull();
});
