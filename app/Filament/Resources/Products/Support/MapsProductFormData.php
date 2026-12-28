<?php

declare(strict_types=1);

namespace App\Filament\Resources\Products\Support;

use App\Enums\BundleChoiceMode;
use App\Enums\BundlePriceMode;
use App\Enums\ProductRelationType;
use App\Enums\StockMovementReason;
use App\Exceptions\AttributeException;
use App\Exceptions\BundleException;
use App\Exceptions\ProductRelationException;
use App\Models\BundleItem;
use App\Models\Product;
use App\Models\User;
use App\Services\Bundles\BundleEditor;
use App\Services\Bundles\BundleLoader;
use App\Services\Bundles\BundlePreview;
use App\Services\Catalog\ProductAttributeEditor;
use App\Services\Catalog\ProductRelationService;
use App\Services\Content\HtmlSanitizer;
use App\Services\Pricing\GroupPriceEditor;
use App\Services\Stock\StockContext;
use App\Services\Stock\StockService;
use App\Services\Variants\SkuGuard;
use App\Support\Money;
use Closure;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * Translates between the form state and the model: `specs` <-> `attributes` (legacy), `typed_specs` <-> tables, sanitized description,
 * and the photo upload keys that are not columns.
 */
trait MapsProductFormData
{
    /**
     * Stock figure the form was filled with (D-052). `stock_qty` is not dehydrated, so a save never writes the
     * possibly stale value from the browser; only a change made by the user goes through StockService::setStock().
     */
    #[Locked]
    public ?int $loadedStockQty = null;

    /**
     * Rows of the typed characteristics editor of the submitted form; null when the editor was not submitted.
     *
     * @var list<array<string, mixed>>|null
     */
    protected ?array $typedSpecs = null;

    /**
     * Links of the «Связанные товары» tab by type value (RL-03); null when the tab was not submitted.
     *
     * @var array<string, list<int>>|null
     */
    protected ?array $relatedLinks = null;

    protected bool $relatedBothWays = false;

    /**
     * The «Состав комплекта» tab of the submitted form (BN-47); null when the tab was not submitted.
     *
     * @var array{rows: array<array-key, mixed>, mode: BundlePriceMode, discount: string|null}|null
     */
    protected ?array $bundleInput = null;

    /**
     * Rows of the «Цены для групп» tab of the submitted form by group key (GP-17); null when the tab was not submitted.
     *
     * @var array<string, mixed>|null
     */
    protected ?array $groupPrices = null;

    /**
     * Warnings (GP-14) of the group prices saved by the last save, shown after it.
     *
     * @var list<string>
     */
    protected array $groupPriceWarnings = [];

    /**
     * The form was filled in the legacy JSON mode (FL-04). The mode is decided again on every request, so after the
     * migration (or after the product got rows) the form would save an empty typed editor or raw JSON over the tables.
     */
    #[Locked]
    public bool $loadedLegacySpecs = false;

    /**
     * Runs the save of the product and writes the typed characteristics in the same transaction (FL-03). A domain
     * error (a word in a number field) is shown as a notification and nothing is saved.
     *
     * A form filled in the legacy JSON mode is refused when the product is no longer a JSON-only one at save time (the
     * migration finished or the product got rows meanwhile): saving it would overwrite the tables.
     *
     * @param  Closure(): Model  $save
     * @param  Model|null  $existing  the record being edited (null on create)
     */
    protected function saveWithAttributes(Closure $save, ?Model $existing = null): Model
    {
        try {
            return DB::transaction(function () use ($save, $existing): Model {
                // NF-142: the locks of the composition are the first of the transaction: ascending ids, before the card alone
                // is locked below or written.
                if ($this->bundleInput !== null && $existing instanceof Product && $existing->isBundle()) {
                    /** @var list<array<string, mixed>> $rows */
                    $rows = array_values($this->bundleInput['rows']);
                    app(BundleEditor::class)->lock($existing->id, $rows);
                }

                if ($this->loadedLegacySpecs && $existing instanceof Product) {
                    $current = Product::withTrashed()->lockForUpdate()->find($existing->getKey());

                    if ($current === null || ! app(ProductAttributeEditor::class)->isLegacy($current)) {
                        throw AttributeException::legacyEditorStale();
                    }
                }

                $record = $save();

                if ($this->bundleInput !== null && $record instanceof Product) {
                    $this->saveBundle($record);
                }

                if ($this->typedSpecs !== null && $record instanceof Product) {
                    app(ProductAttributeEditor::class)->save($record, $this->typedSpecs);
                }

                if ($this->groupPrices !== null && $record instanceof Product && ! $record->has_variants) {
                    $this->groupPriceWarnings = app(GroupPriceEditor::class)->save($record, $this->groupPrices);
                }

                if ($this->relatedLinks !== null && $record instanceof Product) {
                    foreach ($this->relatedLinks as $type => $ids) {
                        app(ProductRelationService::class)->sync($record, ProductRelationType::from($type), $ids, $this->relatedBothWays);
                    }
                }

                return $record;
            });
        } catch (AttributeException|ProductRelationException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            throw new Halt;
        } catch (UniqueConstraintViolationException $e) {
            // D-087: two parallel saves of one SKU: show the ordinary error instead of a 500.
            $error = app(SkuGuard::class)->translate($e);

            if ($error === null) {
                throw $e;
            }

            Notification::make()->danger()->title((string) collect($error->errors())->flatten()->first())->send();

            throw new Halt;
        }
    }

    /**
     * Refuses the save with form errors on the «Цены для групп» tab when a set of rows is invalid (GP-14); warnings do
     * not block and are shown after the save.
     */
    protected function validateGroupPrices(Product $product): void
    {
        // `beforeSave` runs before the state is dehydrated into `$this->groupPrices`: read the raw state.
        $rows = $this->form->getRawState()[GroupPricesEditor::STATE] ?? null;

        if (! is_array($rows) || $product->has_variants) {
            return;
        }

        $exception = GroupPricesEditor::errors($product, $rows);

        if ($exception !== null) {
            Notification::make()->danger()->title(__('admin_group_prices.editor.invalid'))->body(collect($exception->errors())->flatten()->implode("\n"))->send();

            throw $exception;
        }
    }

    protected function notifyGroupPriceWarnings(): void
    {
        if ($this->groupPriceWarnings === []) {
            return;
        }

        Notification::make()->warning()->title(__('admin_group_prices.editor.saved_with_warnings'))->body(implode("\n", $this->groupPriceWarnings))->send();
        $this->groupPriceWarnings = [];
    }

    /**
     * BN-05: the composition goes through BundleEditor, in the transaction of the product. A save that changes nothing
     * of it (and nothing its age check depends on) does not call it: a bundle with a broken component can still be
     * renamed or switched off.
     */
    private function saveBundle(Product $record): void
    {
        /** @var array{rows: array<array-key, mixed>, mode: BundlePriceMode, discount: string|null} $input */
        $input = $this->bundleInput;
        // The keys of the rows as the form knows them: the message goes under the row it is about.
        $keys = array_keys((array) ($this->data[BundleFields::STATE] ?? []));
        /** @var list<array<string, mixed>> $rows */
        $rows = array_values($input['rows']);

        if (! $record->wasRecentlyCreated && ! $record->wasChanged(['age_restriction', 'category_id'])
            && $this->storedRows($record) === array_map(self::rowSignature(...), $rows)
            && $record->bundle_price_mode === $input['mode']
            && ($input['mode'] === BundlePriceMode::Fixed || self::sameDecimal($record->bundle_discount, $input['discount']))) {
            return;
        }

        try {
            app(BundleEditor::class)->save($record, $rows, $input['mode'], $input['discount'], auth()->user() instanceof User ? auth()->user() : null);
        } catch (BundleException $e) {
            $path = match (true) {
                $e->field === 'age_restriction' => 'data.age_restriction',
                $e->row !== null => 'data.'.BundleFields::STATE.'.'.$keys[$e->row].'.unit',
                default => 'data.'.($e->field === 'bundle_discount' ? 'bundle_discount' : BundleFields::STATE),
            };
            Notification::make()->danger()->title($e->getMessage())->send();

            throw ValidationException::withMessages([$path => $e->getMessage()]);
        }
    }

    /**
     * @return list<string>
     */
    private function storedRows(Product $record): array
    {
        $rows = app(BundleLoader::class)->rows([$record->id], true)[$record->id] ?? [];

        return array_map(fn (BundleItem $row): string => self::rowSignature($row->formRow()), $rows);
    }

    /**
     * One composition row as a string: the unit, the quantity and, of a choosable row, its mode and list.
     *
     * @param  array<string, mixed>  $row
     */
    private static function rowSignature(array $row): string
    {
        $unit = (string) ($row['unit'] ?? '');
        $signature = $unit.'*'.(int) ($row['qty'] ?? 0);

        if (! str_starts_with($unit, 'c:')) {
            return $signature;
        }

        $choice = (string) ($row['choice'] ?? '') ?: BundleChoiceMode::Any->value;
        $listed = $choice === BundleChoiceMode::List->value ? array_map('intval', (array) ($row['variants'] ?? [])) : [];
        sort($listed);

        return $signature.'*'.$choice.'*'.implode(',', $listed);
    }

    private static function sameDecimal(?string $stored, ?string $typed): bool
    {
        $typed = str_replace(',', '.', trim((string) $typed));

        return preg_match('/^\d+(\.\d{1,2})?$/', $typed === '' ? '0' : $typed) === 1 && bccomp($stored ?? '0', $typed === '' ? '0' : $typed, 2) === 0;
    }

    /**
     * The price of a new bundle whose price field is hidden, from the composition as submitted.
     *
     * @param  array<string, mixed>  $data
     */
    protected function calculatedBundlePrice(array $data): string
    {
        $input = $this->bundleInput;
        $preview = $input === null ? null : app(BundlePreview::class)->run($input['rows'], $input['mode'], $input['discount'], null, isset($data['category_id']) ? (int) $data['category_id'] : null, null);

        return Money::toRubles($preview['price'] ?? 0);
    }

    /**
     * BN-47: the tab of the composition of an existing bundle.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function fillBundle(Product $product, array $data): array
    {
        if (! $product->isBundle()) {
            return $data;
        }

        $rows = array_map(fn (BundleItem $row): array => $row->formRow(), app(BundleLoader::class)->rows([$product->id], true)[$product->id] ?? []);

        return array_merge($data, [
            BundleFields::STATE => $rows,
            'bundle_price_mode' => ($product->bundle_price_mode ?? BundlePriceMode::Percent)->value,
            'bundle_discount' => $product->bundle_discount ?? '0',
        ]);
    }

    protected function rememberLoadedStock(Product $product): void
    {
        $this->loadedStockQty = $product->stock_qty;
    }

    /**
     * Applies the stock field when the user changed it relative to the loaded value; otherwise re-syncs the
     * field with the real figure (an order may have changed it meanwhile).
     */
    protected function applyStockField(Product $product): void
    {
        // BN-10: the column of a bundle is a cache, not a field of the form.
        if ($product->isBundle()) {
            $product->refresh();
            $this->loadedStockQty = $product->stock_qty;

            return;
        }

        // VR-24: the stock of a card with variants is the sum over them, the field is read-only.
        if ($product->has_variants) {
            $product->refresh();
            $this->loadedStockQty = $product->stock_qty;
            $this->data['stock_qty'] = $product->stock_qty;

            return;
        }

        $raw = $this->form->getRawState()['stock_qty'] ?? null;
        $submitted = $raw === null || $raw === '' ? null : (int) $raw;

        if ($submitted !== $this->loadedStockQty) {
            app(StockService::class)->setStock($product, $submitted, StockContext::because(
                $product->wasRecentlyCreated ? StockMovementReason::Initial : StockMovementReason::Manual,
            ));
        } else {
            $product->refresh();
            $submitted = $product->stock_qty;
        }

        $this->loadedStockQty = $submitted;
        $this->data['stock_qty'] = $submitted;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function fillSpecs(Product $product, array $data): array
    {
        $editor = app(ProductAttributeEditor::class);

        $this->loadedLegacySpecs = $editor->isLegacy($product);

        if ($this->loadedLegacySpecs) {
            $data['specs'] = $product->specs();
        } else {
            $data['typed_specs'] = $editor->load($product);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function prepareProductData(array $data): array
    {
        // Legacy JSON editor: only products that were not migrated send `specs`; otherwise the JSON cache is
        // written by AttributeService and the column must not be touched here.
        if (array_key_exists('specs', $data)) {
            $specs = [];

            foreach ((array) $data['specs'] as $row) {
                $name = trim((string) ($row['name'] ?? ''));

                if ($name !== '') {
                    $specs[] = ['name' => $name, 'value' => trim((string) ($row['value'] ?? ''))];
                }
            }

            $data['attributes'] = $specs;
        }

        $this->typedSpecs = array_key_exists('typed_specs', $data) ? array_values((array) $data['typed_specs']) : null;
        $this->groupPrices = array_key_exists(GroupPricesEditor::STATE, $data) ? (array) $data[GroupPricesEditor::STATE] : null;
        $this->relatedLinks = null;
        $this->relatedBothWays = (bool) ($data[RelatedProductsEditor::BOTH_WAYS] ?? false);
        unset($data[RelatedProductsEditor::BOTH_WAYS]);

        foreach (ProductRelationType::cases() as $type) {
            $field = RelatedProductsEditor::field($type);

            if (array_key_exists($field, $data)) {
                $this->relatedLinks[$type->value] = array_values(array_filter(array_map(
                    fn (mixed $row): int => (int) (is_array($row) ? ($row['product_id'] ?? 0) : 0),
                    (array) $data[$field],
                )));
                unset($data[$field]);
            }
        }

        $this->bundleInput = array_key_exists(BundleFields::STATE, $data) ? [
            'rows' => (array) $data[BundleFields::STATE],
            'mode' => BundlePriceMode::tryFrom((string) (($data['bundle_price_mode'] ?? null) instanceof BundlePriceMode ? $data['bundle_price_mode']->value : ($data['bundle_price_mode'] ?? ''))) ?? BundlePriceMode::Percent,
            'discount' => isset($data['bundle_discount']) ? (string) $data['bundle_discount'] : null,
        ] : null;
        unset($data[BundleFields::STATE], $data['bundle_price_mode'], $data['bundle_discount']);

        $data['description'] = app(HtmlSanitizer::class)->sanitize($data['description'] ?? null) ?: null;
        $data['slug'] = trim((string) ($data['slug'] ?? ''));
        $data['unit'] = trim((string) ($data['unit'] ?? '')) ?: 'шт';

        unset($data['specs'], $data['typed_specs'], $data['new_photos'], $data['file_names'], $data[GroupPricesEditor::STATE], $data[GroupPricesEditor::QTY_STATE]);

        return $data;
    }
}
