<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Enums\BundlePriceMode;
use App\Enums\ImportField;
use App\Enums\ImportIssueLevel;
use App\Enums\ImportMode;
use App\Enums\PhotoMode;
use App\Enums\PriceChangeSource;
use App\Exceptions\AttributeException;
use App\Exceptions\BundleException;
use App\Exceptions\CategoryTreeException;
use App\Exceptions\ImportRowException;
use App\Models\BundleItem;
use App\Models\Import;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Bundles\BundleEditor;
use App\Services\Catalog\CatalogVersion;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Throwable;

/**
 * BN-52, D-335: the bundle step of the import, part of {@see RowImporter}. The chunks put the rows with a composition
 * aside (`imports/{id}/bundles-{chunk}.jsonl`, rewritten with its chunk); when every chunk is done they are applied,
 * at most {@see BUNDLES_PER_STEP} per call, one transaction each, so a bundle with an error is not changed at all.
 */
trait ImportsBundleRows
{
    public const BUNDLES_PER_STEP = 100;

    public function hasPendingBundles(Import $import): bool
    {
        return $this->bundleFiles($import) !== [];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function isBundleRow(array $values, ?Product $product, ImportOptions $options): bool
    {
        if ($options->mode === ImportMode::PricesStock) {
            return false;
        }

        // A discount alone changes an existing bundle.
        return isset($values['composition']) || (isset($values['bundle_discount']) && $product !== null && $product->isBundle());
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function deferBundleRows(Import $import, int $chunkIndex, array $lines): void
    {
        $disk = Storage::disk('local');
        $path = 'imports/'.$import->id.'/bundles-'.str_pad((string) $chunkIndex, 6, '0', STR_PAD_LEFT).'.jsonl';

        if ($lines === []) {
            $disk->delete($path);

            return;
        }

        $disk->put($path, implode("\n", array_map(fn (array $line): string => (string) json_encode($line, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $lines))."\n");
    }

    /**
     * @return list<string> absolute paths, in chunk order
     */
    private function bundleFiles(Import $import): array
    {
        $files = glob(Storage::disk('local')->path('imports/'.$import->id).'/bundles-*.jsonl') ?: [];
        sort($files);

        return $files;
    }

    /**
     * Applies the next rows that were put aside.
     *
     * @return array{touched: list<int>, tasks: list<array<string, mixed>>}
     */
    public function importBundles(Import $import, float $deadline): array
    {
        $file = $this->bundleFiles($import)[0] ?? null;

        if ($file === null) {
            return ['touched' => [], 'tasks' => []];
        }

        $options = $import->importOptions();
        $name = basename($file);
        $done = (int) ($import->analysis['bundle_progress'][$name] ?? 0);
        $all = array_values(array_filter(array_map(
            fn (string $line): mixed => json_decode($line, true),
            file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [],
        ), is_array(...)));
        $lines = array_slice($all, $done, self::BUNDLES_PER_STEP);

        return $this->context->run(PriceChangeSource::Import, $import->id, function () use ($import, $options, $file, $name, $done, $all, $lines, $deadline): array {
            $touched = [];
            $tasks = [];
            $resolver = new CategoryPathResolver;
            $issues = new IssueBatch($import->id);
            $products = $this->loadProducts($lines);
            $columns = $this->attributeColumns($import);
            $warnings = 0;

            if ($options->dryRun) {
                DB::beginTransaction();
            }

            try {
                $this->prepareAttributes($lines, $products, $columns, $issues, $warnings);
                $this->groupPrices = app(GroupPriceImporter::class);
                $counts = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'errors' => 0, 'warnings' => $warnings];

                foreach ($lines as $index => $line) {
                    // At least one row per call, then as many as fit the time.
                    if ($index > 0 && microtime(true) >= $deadline) {
                        break;
                    }

                    $counts = $this->importBundleRow($import, $options, $line, $columns, $resolver, $issues, $counts, $touched, $tasks, $name, $done + $index + 1);
                }
            } finally {
                if ($options->dryRun) {
                    DB::rollBack();
                    $this->tree->flush();
                }
            }

            if ($options->dryRun) {
                // Nothing was written: the counters and the problems are stored after the rollback.
                $issues->flush();
                $this->storeBundleProgress($import, $counts, $name, min(count($all), $done + max(1, count($lines))));
                $touched = [];
                $tasks = [];
            } else {
                $this->tree->flush();
                CatalogVersion::bump();
            }

            $import->refresh();

            if ((int) ($import->analysis['bundle_progress'][$name] ?? 0) >= count($all)) {
                @unlink($file);
            }

            return ['touched' => array_values($touched), 'tasks' => $tasks];
        }, $import->user_id);
    }

    /**
     * @param  array{created: int, updated: int, unchanged: int, errors: int, warnings: int}  $counts
     */
    private function storeBundleProgress(Import $import, array $counts, string $file, int $done): void
    {
        $import->refresh();
        $analysis = $import->analysis ?? [];
        $analysis['bundle_progress'][$file] = $done;

        DB::table('imports')->where('id', $import->id)->update([
            'analysis' => json_encode($analysis, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'created_count' => DB::raw('created_count + '.$counts['created']),
            'updated_count' => DB::raw('updated_count + '.$counts['updated']),
            'unchanged_count' => DB::raw('unchanged_count + '.$counts['unchanged']),
            'error_count' => DB::raw('error_count + '.$counts['errors']),
            'warning_count' => DB::raw('warning_count + '.$counts['warnings']),
            'last_activity_at' => now(),
        ]);
    }

    /**
     * One row. A real run commits the bundle, its counters and the progress together; a dry run only counts.
     *
     * @param  array<string, mixed>  $line
     * @param  list<string>  $columns
     * @param  array{created: int, updated: int, unchanged: int, errors: int, warnings: int}  $counts
     * @param  array<int, int>  $touched
     * @param  list<array<string, mixed>>  $tasks
     * @return array{created: int, updated: int, unchanged: int, errors: int, warnings: int}
     */
    private function importBundleRow(Import $import, ImportOptions $options, array $line, array $columns, CategoryPathResolver $resolver, IssueBatch $issues, array $counts, array &$touched, array &$tasks, string $file, int $done): array
    {
        $row = (int) ($line['row'] ?? 0);
        /** @var array<string, mixed> $values */
        $values = (array) ($line['values'] ?? []);
        $sku = (string) ($values['sku'] ?? '');
        $added = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'errors' => 0, 'warnings' => 0];

        try {
            DB::beginTransaction();
            $product = Product::withTrashed()->where('sku', $sku)->first();

            if (isset($values['stock']) && is_int($values['stock'])) {
                $issues->add($row, ImportIssueLevel::Warning, ImportField::Stock->label(), __('import.warnings.bundle_stock'), $sku);
                $added['warnings']++;
            }

            unset($values['stock']);
            $isNew = $product === null;
            $saved = $this->saveBundle($import, $options, $product, $values, array_values((array) ($line['attributes'] ?? [])), $columns, $resolver, $added, $issues, $row);
            $task = null;
            $photos = $values['photos'] ?? [];

            if ($saved !== null && $options->photoMode !== PhotoMode::Skip && is_array($photos) && $photos !== []) {
                $task = ['type' => 'product', 'id' => $saved->id, 'refs' => array_values(array_map('strval', $photos)), 'mode' => $options->photoMode->value, 'row' => $row];
            }

            if ($isNew) {
                $added['created']++;
            } elseif ($added['updated'] === 0 && $task !== null) {
                $task['unchanged'] = true;
            } elseif ($added['updated'] === 0) {
                $added['unchanged']++;
            }

            $counts = $this->addCounts($counts, $added);

            if (! $options->dryRun) {
                $issues->flush();
                $this->storeBundleProgress($import, $added, $file, $done);
            }

            DB::commit();

            if ($saved !== null) {
                $touched[$saved->id] = $saved->id;

                if ($task !== null) {
                    $tasks[] = $task;
                }
            }

            return $counts;
        } catch (ImportRowException|BundleException|CategoryTreeException|AttributeException|UniqueConstraintViolationException|InvalidArgumentException $e) {
            DB::rollBack();
            $resolver->reset();
            $message = match (true) {
                $e instanceof ImportRowException, $e instanceof BundleException, $e instanceof CategoryTreeException, $e instanceof AttributeException => $e->getMessage(),
                $e instanceof UniqueConstraintViolationException => $this->uniqueViolationMessage($e),
                default => __('import_process.errors.row_failed'),
            };
            $issues->add($row, ImportIssueLevel::Error, ImportField::Composition->label(), $message, $sku);
            $failed = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'errors' => 1, 'warnings' => $added['warnings']];

            if (! $options->dryRun) {
                $issues->flush();
                $this->storeBundleProgress($import, $failed, $file, $done);
            }

            return $this->addCounts($counts, $failed);
        } catch (Throwable $e) {
            DB::rollBack();

            throw $e;
        }
    }

    /**
     * @param  array{created: int, updated: int, unchanged: int, errors: int, warnings: int}  $counts
     * @param  array{created: int, updated: int, unchanged: int, errors: int, warnings: int}  $added
     * @return array{created: int, updated: int, unchanged: int, errors: int, warnings: int}
     */
    private function addCounts(array $counts, array $added): array
    {
        return [
            'created' => $counts['created'] + $added['created'],
            'updated' => $counts['updated'] + $added['updated'],
            'unchanged' => $counts['unchanged'] + $added['unchanged'],
            'errors' => $counts['errors'] + $added['errors'],
            'warnings' => $counts['warnings'] + $added['warnings'],
        ];
    }

    /**
     * Creates or updates one bundle through {@see BundleEditor} (BN-04 checks). Null in a dry run, which only looks the
     * articles up: components created by the file do not exist then.
     *
     * @param  array<string, mixed>  $values
     * @param  list<array{name: string, value: string}>  $attributes
     * @param  list<string>  $columns
     * @param  array{created: int, updated: int, unchanged: int, errors: int, warnings: int}  $added
     */
    private function saveBundle(Import $import, ImportOptions $options, ?Product $product, array $values, array $attributes, array $columns, CategoryPathResolver $resolver, array &$added, IssueBatch $issues, int $row): ?Product
    {
        if ($product !== null && ! $product->isBundle()) {
            throw new ImportRowException(__('bundles.errors.kind_locked'));
        }

        $rows = isset($values['composition'])
            ? $this->bundleRows((array) $values['composition'], $options->dryRun ? $this->stagedSkus($import) : [])
            : null;

        if ($options->dryRun) {
            $added['updated'] = $product === null ? 0 : 1;

            return null;
        }

        /** @var array{mode: string, value: string}|null $discount */
        $discount = $values['bundle_discount'] ?? null;
        $mode = match (true) {
            $discount !== null => BundlePriceMode::from($discount['mode']),
            // «Пусто при заполненной „Цене“»: a fixed price.
            isset($values['price']) => BundlePriceMode::Fixed,
            default => $product->bundle_price_mode ?? BundlePriceMode::Percent,
        };
        $amount = $discount['value'] ?? ($mode === BundlePriceMode::Fixed ? null : ($product->bundle_discount ?? '0'));
        $editor = app(BundleEditor::class);

        if ($product === null) {
            $path = $this->path($values);
            $product = $this->create($values, $attributes, $options, $resolver, bundle: true);
            $rows ??= [];
        } else {
            $rows ??= array_values($product->bundleItems()->get()->map(fn (BundleItem $item): array => [
                'unit' => $item->variant_id === null ? 'p:'.$item->product_id : 'v:'.$item->variant_id,
                'qty' => $item->qty,
            ])->all());
            // The first locks of the row's transaction, in the order of the checkout (NF-142).
            $editor->lock($product->id, $rows);
            $before = [$product->bundle_version, $product->bundle_price_mode, $product->bundle_discount];
            $changed = true;

            // The price mode decides whether the price of the file is taken.
            $product->bundle_price_mode = $mode;
            $this->update($product, $values, $attributes, $columns, $options, $resolver, $changed);

            if ($changed) {
                $added['updated'] = 1;
            }
        }

        $previous = isset($before) ? $this->compositionKey($product) : null;
        $editor->save($product, $rows, $mode, $amount);

        if (isset($before) && ($previous !== $this->compositionKey($product) || $before[1] !== $product->bundle_price_mode || (string) $before[2] !== (string) $product->bundle_discount)) {
            $added['updated'] = 1;
        }

        $ignored = false;

        foreach ($this->writeGroupPrices($product, $values, $options, $ignored) as $message) {
            $issues->add($row, ImportIssueLevel::Warning, null, $message, (string) $product->sku);
            $added['warnings']++;
        }

        return $product;
    }

    private function compositionKey(Product $bundle): string
    {
        return $bundle->bundleItems()->get()->map(fn (BundleItem $item): string => $item->product_id.':'.$item->variant_key.':'.$item->qty)->implode(',');
    }

    /**
     * «АРТИКУЛ×2» entries as composition rows: an article of a variant or of a product, then an optional ×, x or * and
     * the count.
     *
     * @param  array<int|string, mixed>  $entries
     * @param  array<string, true>  $staged  dry run: articles the file itself brings, accepted as found
     * @return list<array{unit: string, qty: int}>
     */
    private function bundleRows(array $entries, array $staged): array
    {
        $rows = [];

        foreach ($entries as $entry) {
            $entry = (string) $entry;
            [$sku, $qty] = [$entry, 1];
            $unit = $this->unitOf($sku);

            if ($unit === null && preg_match('/^(.+?)\s*(?:×|\*|x|х)\s*(\d{1,3})$/iu', $entry, $match) === 1) {
                [$sku, $qty] = [$match[1], (int) $match[2]];
                $unit = $this->unitOf($sku);
            }

            if ($unit === null) {
                if (isset($staged[mb_strtolower($sku, 'UTF-8')])) {
                    continue;
                }

                throw new ImportRowException(__('import.errors.composition_unknown', ['sku' => $sku]));
            }

            $rows[] = ['unit' => $unit, 'qty' => $qty];
        }

        return $rows;
    }

    private function unitOf(string $sku): ?string
    {
        $variant = ProductVariant::query()->where('sku', $sku)->first(['id']);

        if ($variant !== null) {
            return 'v:'.$variant->id;
        }

        $product = Product::query()->where('sku', $sku)->first(['id']);

        return $product === null ? null : 'p:'.$product->id;
    }

    /**
     * @return array<string, true> lower-cased articles of the file
     */
    private function stagedSkus(Import $import): array
    {
        $skus = [];
        $handle = $import->staging_path === null ? false : fopen(Storage::disk('local')->path($import->staging_path), 'rb');

        if ($handle === false) {
            return [];
        }

        while (($line = fgets($handle)) !== false) {
            $sku = json_decode($line, true)['values']['sku'] ?? null;

            if (is_string($sku) && $sku !== '') {
                $skus[mb_strtolower($sku, 'UTF-8')] = true;
            }
        }

        fclose($handle);

        return $skus;
    }
}
