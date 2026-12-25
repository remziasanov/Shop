<?php

declare(strict_types=1);

namespace App\Services\Warehouse;

use App\Enums\StocktakeScope;
use App\Enums\StocktakeStatus;
use App\Exceptions\ImportFileException;
use App\Jobs\ProcessStocktakeFile;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Stocktake;
use App\Services\Bundles\BundleFeatures;
use App\Services\Import\ImportReader;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The counted quantities from an .xlsx or .csv file (IV-07): upload checks in the request, then chunks of 500 rows.
 *
 * A row sets the fact of its line; an empty «Факт» changes nothing. Rows that cannot be counted become report rows
 * without a unit (`book_qty` is null). While a file is being read `issue = seen` marks the lines it has set, so a
 * second row with the same article is a duplicate even in a later chunk; the marks are removed at the end.
 */
final class StocktakeFileReader
{
    public const CHUNK = 500;

    public const MAX_ROWS = 20000;

    public const MAX_BYTES = 10 * 1024 * 1024;

    public const MAX_QTY = 1_000_000;

    public const DISK = 'local';

    public const DIRECTORY = 'stocktakes';

    /** Internal mark, not shown in the report. */
    public const SEEN = 'seen';

    public const ISSUE_BAD_QTY = 'bad_qty';

    public const ISSUE_NOT_FOUND = 'not_found';

    public const ISSUE_CARD = 'card_with_variants';

    public const ISSUE_UNTRACKED = 'untracked';

    public const ISSUE_DUPLICATE = 'duplicate';

    public const ISSUE_OUT_OF_SCOPE = 'out_of_scope';

    public function __construct(
        private readonly ImportReader $reader,
        private readonly StocktakeSnapshot $snapshot,
    ) {}

    /**
     * Check the upload, keep the file and queue its reading.
     *
     * @throws StocktakeException
     */
    public function attach(Stocktake $stocktake, string $path, string $originalName): void
    {
        $extension = mb_strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        if (! in_array($extension, ['xlsx', 'csv'], true)) {
            throw StocktakeException::because('file_type');
        }

        if ((int) filesize($path) > self::MAX_BYTES) {
            throw StocktakeException::because('file_size', ['max' => self::MAX_BYTES / 1024 / 1024]);
        }

        // NF-111: the content decides, not the extension. A zip is a workbook, a text file has no NUL bytes.
        $start = (string) file_get_contents($path, false, null, 0, 65536);
        $zip = str_starts_with($start, "PK\x03\x04");

        if (($extension === 'xlsx') !== $zip || (! $zip && str_contains($start, "\0"))) {
            throw StocktakeException::because('file_type');
        }

        $rows = -1;

        try {
            foreach ($this->reader->open($path) as $row) {
                if (++$rows === 0) {
                    $this->columns($row);
                } elseif ($rows > self::MAX_ROWS) {
                    throw StocktakeException::because('file_rows', ['max' => self::MAX_ROWS]);
                }
            }
        } catch (ImportFileException $e) {
            throw new StocktakeException($e->getMessage(), previous: $e);
        }

        if ($rows < 1) {
            throw StocktakeException::because('file_empty');
        }

        $disk = Storage::disk(self::DISK);
        $stored = self::DIRECTORY.'/'.$stocktake->id.'/'.Str::random(32).'.'.$extension;
        $stream = fopen($path, 'rb') ?: throw StocktakeException::because('file_missing');

        try {
            $disk->put($stored, $stream);
        } finally {
            // The disk may have closed it already.
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        DB::transaction(function () use ($stocktake, $stored, $originalName, $rows): void {
            $locked = Stocktake::query()->lockForUpdate()->findOrFail($stocktake->id);

            if ($locked->status !== StocktakeStatus::Draft) {
                Storage::disk(self::DISK)->delete($stored);

                throw StocktakeException::because('not_draft');
            }

            // A new file replaces the problem rows of the previous one.
            $locked->items()->whereNull('book_qty')->delete();
            $locked->items()->whereNotNull('issue')->update(['issue' => null]);

            $locked->status = StocktakeStatus::Loading;
            $locked->file_path = $stored;
            $locked->file_name = mb_substr($originalName, 0, 255);
            $locked->progress_cursor = 0;
            $locked->progress_done = 0;
            $locked->progress_total = $rows;
            $locked->progress_at = now();
            $locked->error = null;
            $locked->save();
        });

        ProcessStocktakeFile::dispatch($stocktake->id);
    }

    /**
     * Read chunks until the deadline. True when the file is read (or there is nothing to do).
     */
    public function step(int $stocktakeId, ?float $deadline = null): bool
    {
        $stocktake = Stocktake::query()->find($stocktakeId);

        if ($stocktake === null || $stocktake->status !== StocktakeStatus::Loading || $stocktake->file_path === null) {
            return true;
        }

        $disk = Storage::disk(self::DISK);

        if (! $disk->exists($stocktake->file_path)) {
            $this->abort($stocktakeId, __('stocktaking.errors.file_missing'));

            return true;
        }

        $cursor = $stocktake->progress_cursor;
        $columns = null;
        $chunk = [];

        // One pass: rows before the cursor are skipped, chunks are applied while the time lasts.
        foreach ($this->reader->open($disk->path($stocktake->file_path)) as $number => $row) {
            if ($columns === null) {
                $columns = $this->columns($row);

                continue;
            }

            if ($number <= $cursor) {
                continue;
            }

            $chunk[$number] = [trim((string) ($row[$columns['sku']] ?? '')), trim((string) ($row[$columns['fact']] ?? ''))];

            if (count($chunk) >= self::CHUNK) {
                if (! $this->apply($stocktake, $chunk, $cursor)) {
                    return false;
                }

                $cursor = $number;
                $chunk = [];

                if ($deadline !== null && microtime(true) >= $deadline) {
                    return false;
                }
            }
        }

        if ($chunk !== []) {
            if (! $this->apply($stocktake, $chunk, $cursor)) {
                return false;
            }
        }

        $this->finish($stocktakeId);

        return true;
    }

    /**
     * The reading cannot go on: back to counting, with the reason.
     */
    public function abort(int $stocktakeId, string $message): void
    {
        DB::transaction(function () use ($stocktakeId, $message): void {
            $stocktake = Stocktake::query()->lockForUpdate()->find($stocktakeId);

            if ($stocktake === null || $stocktake->status !== StocktakeStatus::Loading || $stocktake->file_path === null) {
                return;
            }

            $this->close($stocktake);
            $stocktake->error = mb_substr($message, 0, 500);
            $stocktake->save();
        });
    }

    private function finish(int $stocktakeId): void
    {
        DB::transaction(function () use ($stocktakeId): void {
            $stocktake = Stocktake::query()->lockForUpdate()->find($stocktakeId);

            if ($stocktake === null || $stocktake->status !== StocktakeStatus::Loading) {
                return;
            }

            $this->close($stocktake);
            $stocktake->save();
        });
    }

    /**
     * Back to `draft`: the duplicate marks go, the counters are recomputed. The caller saves.
     */
    private function close(Stocktake $stocktake): void
    {
        $stocktake->items()->where('issue', self::SEEN)->update(['issue' => null]);
        $stocktake->status = StocktakeStatus::Draft;
        $stocktake->lines_total = $stocktake->items()->whereNotNull('book_qty')->count();
        $stocktake->lines_counted = $stocktake->items()->whereNotNull('book_qty')->whereNotNull('counted_qty')->count();
    }

    /**
     * One chunk in one transaction. False when another runner has moved the cursor.
     *
     * @param  array<int, array{0: string, 1: string}>  $chunk  source row number => [article, fact]
     */
    private function apply(Stocktake $stocktake, array $chunk, int $cursor): bool
    {
        $skus = array_values(array_unique(array_filter(array_column($chunk, 0), fn (string $sku): bool => $sku !== '')));
        $variants = [];
        $products = [];

        // Read outside the transaction: a plain read inside it would fix the view before the units are locked.
        foreach (ProductVariant::query()->whereIn('sku', $skus)->whereHas('product', fn ($query) => $query->withoutTrashed())->get(['id', 'product_id', 'sku', 'stock_qty']) as $variant) {
            $variants[mb_strtolower($variant->sku)] = $variant;
        }

        // BN-10: a bundle is not a unit of stock.
        foreach (Product::query()->whereIn('sku', $skus)->tap(fn ($query) => app(BundleFeatures::class)->excludeBundles($query))->get(['id', 'sku', 'name', 'stock_qty', 'has_variants']) as $product) {
            $products[mb_strtolower($product->sku)] = $product;
        }

        $parentIds = $this->snapshot->parents(array_values(array_map(fn (ProductVariant $variant): int => $variant->id, $variants)));
        $last = (int) array_key_last($chunk);

        return DB::transaction(function () use ($stocktake, $chunk, $cursor, $last, $variants, $products, $parentIds): bool {
            $locked = Stocktake::query()->lockForUpdate()->find($stocktake->id);

            if ($locked === null || $locked->status !== StocktakeStatus::Loading || $locked->progress_cursor !== $cursor) {
                return false;
            }

            $lines = $this->linesOf($locked, $variants, $products);

            if ($locked->scope === StocktakeScope::File) {
                $lines += $this->createLines($locked, $lines, $variants, $products, $parentIds);
            }

            $problems = [];
            $changes = [];

            foreach ($chunk as [$sku, $fact]) {
                if ($sku === '' && $fact === '') {
                    continue;
                }

                $key = mb_strtolower($sku);
                $variant = $variants[$key] ?? null;
                $product = $variant === null ? ($products[$key] ?? null) : null;
                $line = $variant !== null ? ($lines['v'.$variant->id] ?? null) : ($product !== null ? ($lines['p'.$product->id] ?? null) : null);

                if ($line === null) {
                    $issue = match (true) {
                        $variant !== null => $variant->stock_qty === null ? self::ISSUE_UNTRACKED : self::ISSUE_OUT_OF_SCOPE,
                        $product === null => self::ISSUE_NOT_FOUND,
                        $product->has_variants => self::ISSUE_CARD,
                        $product->stock_qty === null => self::ISSUE_UNTRACKED,
                        default => self::ISSUE_OUT_OF_SCOPE,
                    };
                    $problems[] = $this->problem($locked, $sku, (string) $product?->name, $issue);

                    continue;
                }

                $change = $changes[$line['id']] ?? ['issue' => $line['issue'], 'counted' => $line['counted']];
                $duplicate = $change['issue'] !== null;
                $issue = $duplicate ? self::ISSUE_DUPLICATE : self::SEEN;

                if ($fact !== '') {
                    $qty = $this->quantity($fact);

                    if ($qty === null) {
                        $issue = self::ISSUE_BAD_QTY;
                    } else {
                        $change['counted'] = $qty;
                    }
                }

                $change['issue'] = $issue;
                $changes[$line['id']] = $change;
            }

            // Grouped: one UPDATE per distinct pair instead of one per row.
            $groups = [];

            foreach ($changes as $id => $change) {
                $groups[($change['counted'] ?? '-').'|'.$change['issue']][] = $id;
            }

            foreach ($groups as $ids) {
                DB::table('stocktake_items')->whereIn('id', $ids)->update(['counted_qty' => $changes[$ids[0]]['counted'], 'issue' => $changes[$ids[0]]['issue']]);
            }

            if ($problems !== []) {
                DB::table('stocktake_items')->insert($problems);
            }

            $locked->progress_cursor = $last;
            $locked->progress_done = min($locked->progress_total, $locked->progress_done + count($chunk));
            $locked->progress_at = now();
            $locked->error = null;
            $locked->save();

            return true;
        }, 3);
    }

    /**
     * The lines of the document for the matched units, keyed `v{variant}` / `p{product}`.
     *
     * @param  array<string, ProductVariant>  $variants
     * @param  array<string, Product>  $products
     * @return array<string, array{id: int, issue: string|null, counted: int|null}>
     */
    private function linesOf(Stocktake $stocktake, array $variants, array $products): array
    {
        $variantIds = array_values(array_map(fn (ProductVariant $variant): int => $variant->id, $variants));
        $productIds = array_values(array_map(fn (Product $product): int => $product->id, $products));

        if ($variantIds === [] && $productIds === []) {
            return [];
        }

        $rows = DB::table('stocktake_items')
            ->where('stocktake_id', $stocktake->id)
            ->whereNotNull('book_qty')
            ->where(function ($query) use ($variantIds, $productIds): void {
                $query->whereIn('variant_id', $variantIds)
                    ->orWhere(fn ($own) => $own->whereIn('product_id', $productIds)->whereNull('variant_id')->whereNull('variant_label'));
            })
            ->lockForUpdate()
            ->get(['id', 'product_id', 'variant_id', 'issue', 'counted_qty']);
        $lines = [];

        foreach ($rows as $row) {
            $lines[$row->variant_id !== null ? 'v'.$row->variant_id : 'p'.$row->product_id] = [
                'id' => (int) $row->id,
                'issue' => $row->issue,
                'counted' => $row->counted_qty === null ? null : (int) $row->counted_qty,
            ];
        }

        return $lines;
    }

    /**
     * «Только позиции из файла»: lines and their snapshot are made while the file is read.
     *
     * @param  array<string, array{id: int, issue: string|null, counted: int|null}>  $existing
     * @param  array<string, ProductVariant>  $variants
     * @param  array<string, Product>  $products
     * @param  list<int>  $parentIds
     * @return array<string, array{id: int, issue: string|null, counted: int|null}>
     */
    private function createLines(Stocktake $stocktake, array $existing, array $variants, array $products, array $parentIds): array
    {
        $newVariants = [];
        $newProducts = [];

        foreach ($variants as $variant) {
            if (! isset($existing['v'.$variant->id])) {
                $newVariants[] = $variant->id;
            }
        }

        foreach ($products as $key => $product) {
            if (! isset($variants[$key]) && ! $product->has_variants && ! isset($existing['p'.$product->id])) {
                $newProducts[] = $product->id;
            }
        }

        $rows = $this->snapshot->lines($stocktake, $newProducts, $newVariants, $parentIds);

        if ($rows === []) {
            return [];
        }

        DB::table('stocktake_items')->insert($rows);
        $stocktake->lines_total += count($rows);

        return $this->linesOf($stocktake, $variants, $products);
    }

    /**
     * @return array<string, mixed>
     */
    private function problem(Stocktake $stocktake, string $sku, string $name, string $issue): array
    {
        return ['stocktake_id' => $stocktake->id, 'sku' => mb_substr($sku, 0, 100), 'name' => mb_substr($name, 0, 500), 'issue' => $issue];
    }

    /**
     * A whole number from 0 to a million, else null.
     */
    private function quantity(string $value): ?int
    {
        $value = str_replace([' ', "\u{00A0}"], '', $value);

        if (preg_match('/^\d{1,7}$/', $value) !== 1 || (int) $value > self::MAX_QTY) {
            return null;
        }

        return (int) $value;
    }

    /**
     * @param  list<string|null>  $header
     * @return array{sku: int, fact: int}
     *
     * @throws StocktakeException
     */
    private function columns(array $header): array
    {
        $names = array_map(fn (?string $cell): string => mb_strtolower(trim((string) $cell)), $header);
        $sku = array_search(mb_strtolower(__('stocktaking.file.sku')), $names, true);
        $fact = array_search(mb_strtolower(__('stocktaking.file.fact')), $names, true);

        if ($sku === false || $fact === false) {
            throw StocktakeException::because('file_columns');
        }

        return ['sku' => $sku, 'fact' => $fact];
    }
}
