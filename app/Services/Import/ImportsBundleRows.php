<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Enums\AgeRestriction;
use App\Enums\BundleChoiceMode;
use App\Enums\BundlePriceMode;
use App\Enums\ImportField;
use App\Enums\ImportIssueLevel;
use App\Enums\ImportMode;
use App\Enums\PhotoMode;
use App\Enums\PriceChangeSource;
use App\Enums\ProductKind;
use App\Exceptions\AttributeException;
use App\Exceptions\BundleException;
use App\Exceptions\CategoryTreeException;
use App\Exceptions\ImportRowException;
use App\Models\BundleItem;
use App\Models\Import;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Bundles\BundleEditor;
use App\Services\Bundles\BundleFeatures;
use App\Services\Bundles\BundleLoader;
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

            // The articles the file brings, read once per step (dry run only).
            $staged = $options->dryRun ? $this->stagedSkus($import) : [];
            $processed = 0;

            try {
                $this->prepareAttributes($lines, $products, $columns, $issues, $warnings);
                $this->groupPrices = app(GroupPriceImporter::class)->forImport($import);
                $counts = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'errors' => 0, 'warnings' => $warnings];

                foreach ($lines as $index => $line) {
                    // At least one row per call, then as many as fit the time.
                    if ($index > 0 && microtime(true) >= $deadline) {
                        break;
                    }

                    $counts = $this->importBundleRow($import, $options, $line, $columns, $resolver, $issues, $counts, $touched, $tasks, $name, $done + $index + 1, $staged);
                    $processed++;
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
                $this->storeBundleProgress($import, $counts, $name, min(count($all), $done + $processed));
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
     * @param  array<string, bool>  $staged  see {@see stagedSkus()}
     * @return array{created: int, updated: int, unchanged: int, errors: int, warnings: int}
     */
    private function importBundleRow(Import $import, ImportOptions $options, array $line, array $columns, CategoryPathResolver $resolver, IssueBatch $issues, array $counts, array &$touched, array &$tasks, string $file, int $done, array $staged): array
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
            $saved = $this->saveBundle($options, $product, $values, array_values((array) ($line['attributes'] ?? [])), $columns, $resolver, $added, $issues, $row, $staged);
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
     * Creates or updates one bundle through {@see BundleEditor} (BN-04 checks). Null in a dry run, which runs the same
     * checks without saving a composition. A row that leaves the composition, the mode and the discount as they are is not saved
     * again, so the composition version stays.
     *
     * @param  array<string, mixed>  $values
     * @param  list<array{name: string, value: string}>  $attributes
     * @param  list<string>  $columns
     * @param  array{created: int, updated: int, unchanged: int, errors: int, warnings: int}  $added
     * @param  array<string, bool>  $staged
     */
    private function saveBundle(ImportOptions $options, ?Product $product, array $values, array $attributes, array $columns, CategoryPathResolver $resolver, array &$added, IssueBatch $issues, int $row, array $staged): ?Product
    {
        if ($product !== null && ! $product->isBundle()) {
            throw new ImportRowException(__('bundles.errors.kind_locked'));
        }

        $complete = true;
        $rows = isset($values['composition'])
            ? $this->bundleRows((array) $values['composition'], (string) ($values['sku'] ?? ''), $staged, $complete)
            : null;

        /** @var array{mode: string, value: string}|null $discount */
        $discount = $values['bundle_discount'] ?? null;
        $mode = match (true) {
            $discount !== null => BundlePriceMode::from($discount['mode']),
            // «Пусто при заполненной „Цене“»: a fixed price.
            isset($values['price']) => BundlePriceMode::Fixed,
            default => $product->bundle_price_mode ?? BundlePriceMode::Percent,
        };
        $amount = $mode === BundlePriceMode::Fixed ? null : ($discount['value'] ?? ($product->bundle_discount ?? '0'));
        $editor = app(BundleEditor::class);
        // A choosable row keeps its mode and list: a row changing only the discount names the composition as it is.
        $current = $product === null ? [] : array_map(
            fn (BundleItem $item): array => self::ordered($item->formRow()),
            app(BundleLoader::class)->rows([$product->id], true)[$product->id] ?? [],
        );
        $rows ??= $current;

        if ($product === null) {
            if ($options->dryRun) {
                $editor->check($this->draftBundle($values, $resolver), $rows, $complete, $mode, $amount);

                return null;
            }

            $product = $this->create($values, $attributes, $options, $resolver, bundle: true);
            $editor->save($product, $rows, $mode, $amount);
        } else {
            // The first locks of the row's transaction, in the order of the checkout (NF-142).
            $editor->lock($product->id, $rows);
            // With an article of the file left out the rows are not the whole composition: it changes.
            $same = $complete && $rows === $current && $product->bundle_price_mode === $mode
                && ($amount === null ? $product->bundle_discount === null : $product->bundle_discount !== null && bccomp(str_replace(',', '.', $amount), $product->bundle_discount, 2) === 0);
            $changed = true;

            // The price mode of the row decides whether the price of the file is taken. A dry run writes the card like
            // the chunks do, inside its rolled back transaction, so that the counters are those of the real run.
            $this->update($product, $values, $attributes, $columns, $options, $resolver, $changed, $mode);

            if ($same || $options->dryRun) {
                // Nothing of the composition to write; a change of the card is still checked against it (BN-08).
                $editor->check($product, $rows, $complete, $mode, $amount);
            } else {
                $editor->save($product, $rows, $mode, $amount);
            }

            $added['updated'] = $changed || ! $same ? 1 : 0;
        }

        $groups = false;

        foreach ($this->writeGroupPrices($product, $values, $options, $groups) as $message) {
            $issues->add($row, ImportIssueLevel::Warning, null, $message, (string) $product->sku);
            $added['warnings']++;
        }

        if ($groups && $added['created'] === 0) {
            $added['updated'] = 1;
        }

        return $options->dryRun ? null : $product;
    }

    /**
     * The card a dry run would create, for the checks only: its age restriction and category count (BN-08). No
     * category is created.
     *
     * @param  array<string, mixed>  $values
     */
    private function draftBundle(array $values, CategoryPathResolver $resolver): Product
    {
        $card = new Product;
        $card->id = 0;
        $card->kind = ProductKind::Bundle;
        $card->has_variants = false;
        $card->category_id = (int) $resolver->resolve($this->path($values), false);
        $card->age_restriction = isset($values['age']) && is_int($values['age']) && $values['age'] > 0 ? AgeRestriction::fromAge($values['age']) : null;

        return $card;
    }

    /**
     * «АРТИКУЛ×2» entries as composition rows: an article of a variant or of a product, then an optional count after ×
     * or *, or after a separate «x» (a glued one belongs to the article: «FLEX10»).
     *
     * @param  array<int|string, mixed>  $entries
     * @param  string  $own  the article of the bundle itself
     * @param  array<string, bool>  $staged  dry run: see {@see stagedSkus()}; those articles are left out of the rows
     * @param  bool  $complete  set to false when an article of the file was left out
     * @return list<array<string, mixed>>
     */
    private function bundleRows(array $entries, string $own, array $staged, bool &$complete): array
    {
        $rows = [];
        $left = [];
        $choiceCards = [];

        foreach ($entries as $entry) {
            $entry = (string) $entry;
            [$sku, $qty] = [$entry, 1];
            $unit = $this->unitOf($sku);

            if ($unit === null && preg_match('/^(.+?)(?:\s*[×*]\s*|\s+[xх]\s*)(\d{1,3})$/iu', $entry, $match) === 1) {
                [$sku, $qty] = [$match[1], (int) $match[2]];
                $unit = $this->unitOf($sku);
            }

            // BN-70: the third step, only for what neither of the two read as an article: «CARD[*]», «CARD[A|B]».
            // An article that a row of the same file creates is an article, brackets and all (dry run).
            if ($unit === null && ! isset($staged[mb_strtolower($sku, 'UTF-8')]) && preg_match('/^(.+?)\s*\[(.*)\]$/u', $sku, $match) === 1) {
                $choice = $this->choiceRow(trim($match[1]), trim($match[2]), $qty, $own, $staged, $complete, $choiceCards);

                if ($choice !== false) {
                    if ($choice !== null) {
                        $rows[] = $choice;
                    }

                    continue;
                }
            }

            // Told the same way whether the card exists yet or not.
            if (mb_strtolower($sku, 'UTF-8') === mb_strtolower($own, 'UTF-8')) {
                throw new ImportRowException(__('bundles.errors.self'));
            }

            if ($unit === null) {
                $inFile = $staged[mb_strtolower($sku, 'UTF-8')] ?? null;

                if ($inFile !== null) {
                    // What the real run would say of this entry (BN-04), before the component exists.
                    if ($inFile) {
                        throw new ImportRowException(__('bundles.errors.nested', ['name' => $sku]));
                    }

                    if ($qty < 1 || $qty > BundleFeatures::MAX_PART_QTY) {
                        throw new ImportRowException(__('bundles.errors.qty', ['max' => BundleFeatures::MAX_PART_QTY]));
                    }

                    if (isset($left[mb_strtolower($sku, 'UTF-8')])) {
                        throw new ImportRowException(__('bundles.errors.duplicate'));
                    }

                    $left[mb_strtolower($sku, 'UTF-8')] = true;
                    $complete = false;

                    continue;
                }

                throw new ImportRowException(__('import.errors.composition_unknown', ['sku' => $sku]));
            }

            $rows[] = ['unit' => $unit, 'qty' => $qty];
        }

        return $rows;
    }

    /**
     * The row of «CARD[…]». False: the article before the brackets is no card, so the entry is an unknown article; null:
     * a card or a variant is further down in the file of a dry run.
     *
     * @param  array<string, bool>  $staged
     * @param  array<string, bool>  $cards  choosable cards met so far, to count the rows and refuse a repeat
     * @return array{unit: string, qty: int, choice: string, variants?: list<int>}|false|null
     */
    private function choiceRow(string $sku, string $inside, int $qty, string $own, array $staged, bool &$complete, array &$cards): array|false|null
    {
        $key = mb_strtolower($sku, 'UTF-8');
        $card = Product::query()->where('sku', $sku)->first(['id', 'has_variants', 'kind']);

        if ($card === null && ! isset($staged[$key])) {
            return false;
        }

        $features = app(BundleFeatures::class);

        // What the real run would say, told in the dry run too.
        if (! $features->choiceAllowed()) {
            throw new ImportRowException(__('bundles.errors.choice_off'));
        }

        if ($key === mb_strtolower($own, 'UTF-8')) {
            throw new ImportRowException(__('bundles.errors.self'));
        }

        if (isset($cards[$key])) {
            throw new ImportRowException(__('bundles.errors.duplicate'));
        }

        $cards[$key] = true;

        if (count($cards) > $features->choiceMaxRows()) {
            throw new ImportRowException(__('bundles.errors.choice_rows', ['max' => $features->choiceMaxRows()]));
        }

        if ($qty < 1 || $qty > BundleFeatures::MAX_PART_QTY) {
            throw new ImportRowException(__('bundles.errors.qty', ['max' => BundleFeatures::MAX_PART_QTY]));
        }

        $any = in_array(mb_strtolower($inside, 'UTF-8'), ['*', 'все', 'all'], true);
        $names = $any ? [] : array_values(array_unique(array_filter(array_map(trim(...), explode('|', $inside)), fn (string $name): bool => $name !== '')));

        if (! $any && count($names) < 2) {
            throw new ImportRowException(__('bundles.errors.choice_list_min'));
        }

        if (count($names) > $features->choiceMaxVariants()) {
            throw new ImportRowException(__('bundles.errors.choice_variants', ['max' => $features->choiceMaxVariants()]));
        }

        $later = $card === null || (! $card->has_variants && isset($staged[$key]));
        $ids = [];

        // One query for the whole list.
        $found = [];

        if (! $later && $names !== []) {
            foreach (ProductVariant::query()->where('product_id', $card->id)->whereIn('sku', $names)->get(['id', 'sku']) as $variant) {
                $found[mb_strtolower($variant->sku, 'UTF-8')] = $variant->id;
            }
        }

        foreach ($later ? [] : $names as $name) {
            $id = $found[mb_strtolower($name, 'UTF-8')] ?? null;

            if ($id === null) {
                if (! isset($staged[mb_strtolower($name, 'UTF-8')])) {
                    throw new ImportRowException(__('bundles.errors.choice_foreign'));
                }

                $later = true;

                break;
            }

            $ids[] = (int) $id;
        }

        if ($later) {
            $complete = false;

            return null;
        }

        return ['unit' => 'c:'.$card->id, 'qty' => $qty, 'choice' => $any ? BundleChoiceMode::Any->value : BundleChoiceMode::List->value,
            ...($any ? [] : ['variants' => self::sorted($ids)])];
    }

    /**
     * A stored row in the form the file rows are compared in: the list in one order.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function ordered(array $row): array
    {
        if (isset($row['variants'])) {
            $row['variants'] = self::sorted(array_map('intval', (array) $row['variants']));
        }

        return $row;
    }

    /**
     * @param  array<array-key, int>  $ids
     * @return list<int>
     */
    private static function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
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
     * @return array<string, bool> lower-cased articles of the valid rows of the file => the row is a bundle
     */
    private function stagedSkus(Import $import): array
    {
        $skus = [];
        $handle = $import->staging_path === null ? false : fopen(Storage::disk('local')->path($import->staging_path), 'rb');

        if ($handle === false) {
            return [];
        }

        while (($line = fgets($handle)) !== false) {
            $staged = json_decode($line, true);
            $values = $staged['values'] ?? [];
            $sku = $values['sku'] ?? null;

            // A row with errors creates nothing: its article will not be there.
            if (is_string($sku) && $sku !== '' && ($staged['errors'] ?? []) === []) {
                $skus[mb_strtolower($sku, 'UTF-8')] = isset($values['composition']);
            }
        }

        fclose($handle);

        return $skus;
    }
}
