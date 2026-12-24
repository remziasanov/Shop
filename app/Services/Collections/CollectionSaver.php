<?php

declare(strict_types=1);

namespace App\Services\Collections;

use App\Enums\AttributeType;
use App\Enums\AuditAction;
use App\Enums\CatalogSort;
use App\Enums\CollectionMode;
use App\Exceptions\ImageProcessingException;
use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Category;
use App\Models\Collection;
use App\Models\Product;
use App\Services\Seo\IndexNowEvents;
use App\Services\Users\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The one way a collection is written (CL-24): whitelisted fields only, the rules checked against the catalog, the
 * cover processed, the manual list synchronized, one transaction, one change of the catalog version (the observer)
 * and the journal.
 */
final class CollectionSaver
{
    public const MAX_PRODUCTS = 500;

    private const FIELDS = [
        'name', 'slug', 'summary', 'description', 'mode', 'default_sort', 'filter_category_id', 'is_active', 'starts_at',
        'ends_at', 'in_index', 'sort_order', 'visible_group_ids', 'blocks_top', 'blocks_bottom', 'noindex', 'meta_title', 'meta_description',
    ];

    public function __construct(
        private readonly CollectionImages $images,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data  form data: the fields, `rule_*`, `product_ids`, `new_image`, `remove_image`
     *
     * @throws ValidationException
     */
    public function save(?Collection $collection, array $data): Collection
    {
        $new = $collection === null;
        $collection ??= new Collection;
        $values = array_intersect_key($data, array_flip(self::FIELDS));

        $mode = CollectionMode::tryFrom((string) (($values['mode'] ?? null) instanceof CollectionMode ? $values['mode']->value : ($values['mode'] ?? $collection->mode->value))) ?? CollectionMode::Manual;
        $values['mode'] = $mode;

        if (array_key_exists('visible_group_ids', $values)) {
            $values['visible_group_ids'] = Collection::normalizeGroupIds($values['visible_group_ids']);
        }

        foreach (['summary', 'meta_title', 'meta_description'] as $field) {
            if (array_key_exists($field, $values)) {
                $values[$field] = trim((string) $values[$field]) === '' ? null : trim((string) $values[$field]);
            }
        }

        if (array_key_exists('filter_category_id', $values)) {
            $id = (int) $values['filter_category_id'];
            $values['filter_category_id'] = $id > 0 && Category::query()->whereKey($id)->exists() ? $id : null;
        }

        $sort = (string) ($values['default_sort'] ?? $collection->default_sort);
        $valid = CatalogSort::tryFrom($sort) !== null || ($sort === CollectionFilter::MANUAL_SORT && $mode === CollectionMode::Manual);
        // CL-11: a manual collection is ordered by hand unless the owner chose otherwise.
        $values['default_sort'] = $valid && ! ($new && $mode === CollectionMode::Manual && ! array_key_exists('default_sort', $data))
            ? $sort
            : ($mode === CollectionMode::Manual ? CollectionFilter::MANUAL_SORT : CatalogSort::Default->value);

        if (array_key_exists('rule_categories', $data) || array_key_exists('rule_price_from', $data) || ($new && $mode === CollectionMode::Rules)) {
            $rules = $this->keepDeadConditions($this->checked(CollectionRules::fromForm($data)), $collection);

            if ($mode === CollectionMode::Rules && ! $rules->isSufficient()) {
                throw ValidationException::withMessages(['data.rule_categories' => __('collections.errors.rules_required')]);
            }

            if ($rules->priceFrom !== null && $rules->priceTo !== null && $rules->priceTo < $rules->priceFrom) {
                throw ValidationException::withMessages(['data.rule_price_to' => __('collections.errors.price_range')]);
            }

            // CL-24: the other mode's list and rules are kept, the chosen mode acts.
            if ($rules->toArray() !== [] || $mode === CollectionMode::Rules) {
                $values['rules'] = $rules->toArray();
            }
        }

        $productIds = null;

        if (array_key_exists('product_ids', $data)) {
            $productIds = $this->productIds((array) $data['product_ids']);
        }

        $previousImage = $collection->image_path;
        $upload = $data['new_image'] ?? null;
        $upload = is_array($upload) ? (reset($upload) ?: null) : $upload;
        $written = null;

        if (is_string($upload) && $upload !== '') {
            try {
                $written = $values['image_path'] = $this->images->process($upload);
            } catch (ImageProcessingException $e) {
                if (! $e->isStorageFailure()) {
                    $this->images->deleteUpload($upload);
                }

                throw ValidationException::withMessages(['data.new_image' => $e->getMessage()]);
            }
        } elseif (! empty($data['remove_image'])) {
            $values['image_path'] = null;
        }

        try {
            DB::transaction(function () use ($collection, $values, $productIds, $new): void {
                $before = $collection->exists ? [$collection->rules, $collection->mode, $this->storedIds($collection), $collection->is_active] : null;

                $collection->fill($values)->save();

                if ($productIds !== null) {
                    $sync = [];

                    foreach ($productIds as $position => $id) {
                        $sync[$id] = ['sort_order' => $position + 1];
                    }

                    $collection->products()->sync($sync);
                }

                $this->journal($collection, $new ? null : $before);

                // A manual list is part of the page but not of the row (CL-21).
                if ($before !== null && $before[2] !== $this->storedIds($collection)) {
                    app(IndexNowEvents::class)->collectionProductsChanged($collection);
                }
            });
        } catch (Throwable $e) {
            $this->images->delete($written);

            throw $e;
        }

        if ($previousImage !== $collection->image_path) {
            DB::afterCommit(fn () => $this->images->delete($previousImage));
        }

        if (is_string($upload) && $upload !== '') {
            $this->images->deleteUpload($upload);
        }

        return $collection;
    }

    /**
     * CL-24 «Создать копию»: a switched-off copy with a new slug and its own files.
     */
    public function duplicate(Collection $source): Collection
    {
        $written = [];

        try {
            return DB::transaction(function () use ($source, &$written): Collection {
                $copy = $source->replicate(['slug', 'period_announced', 'is_active', 'image_path', 'blocks_top', 'blocks_bottom']);
                $copy->name = mb_substr(__('collections.admin.copy_name', ['name' => $source->name]), 0, 150);
                $copy->slug = '';
                $copy->is_active = false;
                $copy->image_path = $this->images->copy($source->image_path, $written);
                $copy->blocks_top = $this->images->copyBlocks($source->blocks_top, $written);
                $copy->blocks_bottom = $this->images->copyBlocks($source->blocks_bottom, $written);
                $copy->save();

                foreach (DB::table('collection_products')->where('collection_id', $source->id)->orderBy('sort_order')->get() as $row) {
                    DB::table('collection_products')->insert(['collection_id' => $copy->id, 'product_id' => $row->product_id, 'sort_order' => $row->sort_order]);
                }

                $this->audit->record(AuditAction::CollectionCreated, subject: $copy, data: ['copy_of' => $source->id]);

                return $copy;
            });
        } catch (Throwable $e) {
            $this->images->deleteWritten($written);

            throw $e;
        }
    }

    /**
     * «Добавить в подборку» of the product list (CL-03): manual collections only, duplicates are skipped, at most
     * {@see MAX_PRODUCTS} products.
     *
     * @param  list<int>  $productIds
     * @return array{added: int, skipped: int, over_limit: int}
     */
    public function addProducts(Collection $collection, array $productIds): array
    {
        return DB::transaction(function () use ($collection, $productIds): array {
            $locked = Collection::query()->lockForUpdate()->findOrFail($collection->id);

            if ($locked->mode !== CollectionMode::Manual) {
                throw ValidationException::withMessages(['collection_id' => __('collections.errors.manual_only')]);
            }

            $existing = $this->storedIds($locked);
            $valid = $this->productIds($productIds, PHP_INT_MAX);
            $new = array_values(array_diff($valid, $existing));
            $room = max(0, self::MAX_PRODUCTS - count($existing));
            $insert = array_slice($new, 0, $room);
            $position = (int) DB::table('collection_products')->where('collection_id', $locked->id)->max('sort_order');

            foreach ($insert as $id) {
                DB::table('collection_products')->insert(['collection_id' => $locked->id, 'product_id' => $id, 'sort_order' => ++$position]);
            }

            if ($insert !== []) {
                $locked->touch();
                app(IndexNowEvents::class)->collectionProductsChanged($locked);
                $this->audit->record(AuditAction::CollectionUpdated, subject: $locked, data: ['added' => count($insert)]);
            }

            return ['added' => count($insert), 'skipped' => count($valid) - count($new), 'over_limit' => count($new) - count($insert)];
        });
    }

    /**
     * CL-04: values that do not exist are dropped; a condition that loses every value stays and matches nothing.
     */
    public function checked(CollectionRules $rules): CollectionRules
    {
        $categories = $rules->categories;

        if ($categories !== null) {
            $known = Category::query()->whereIn('id', $categories)->pluck('id')->map(fn ($id): int => (int) $id)->all();
            $categories = array_values(array_intersect($categories, $known));
        }

        $brands = $rules->brands;

        if ($brands !== null) {
            $known = Product::query()->whereIn('brand', $brands)->distinct()->pluck('brand')->map(fn ($brand): string => (string) $brand)->all();
            $brands = array_values(array_intersect($brands, $known));
        }

        $attributes = [];

        foreach ($rules->attributes as $condition) {
            $list = Attribute::query()->whereKey($condition['attribute_id'])->where('type', AttributeType::List->value)->exists();
            $values = $list
                ? AttributeValue::query()->where('attribute_id', $condition['attribute_id'])->whereIn('id', $condition['value_ids'])->pluck('id')->map(fn ($id): int => (int) $id)->all()
                : [];
            $attributes[] = ['attribute_id' => $condition['attribute_id'], 'value_ids' => array_values(array_intersect($condition['value_ids'], $values))];
        }

        return new CollectionRules($categories, $brands, $attributes, $rules->priceFrom, $rules->priceTo, $rules->flags, $rules->discounted, $rules->inStock, $rules->newDays);
    }

    /**
     * CL-04: a stored category or brand condition that lost every value shows as an empty field in the form. Saving the
     * form must not turn it into «no condition» (a wider collection): it stays until other values are chosen.
     */
    private function keepDeadConditions(CollectionRules $rules, Collection $collection): CollectionRules
    {
        if (! $collection->exists) {
            return $rules;
        }

        $stored = $this->checked(CollectionRules::fromArray($collection->rules));

        return new CollectionRules(
            $rules->categories ?? ($stored->categories === [] ? [] : null),
            $rules->brands ?? ($stored->brands === [] ? [] : null),
            $rules->attributes, $rules->priceFrom, $rules->priceTo, $rules->flags, $rules->discounted, $rules->inStock, $rules->newDays,
        );
    }

    /** @return list<int> */
    private function storedIds(Collection $collection): array
    {
        return DB::table('collection_products')->where('collection_id', $collection->id)->orderBy('sort_order')->pluck('product_id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * Existing products in the submitted order without duplicates.
     *
     * @param  array<array-key, mixed>  $ids
     * @return list<int>
     *
     * @throws ValidationException
     */
    private function productIds(array $ids, int $limit = self::MAX_PRODUCTS): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $ids), fn (int $id): bool => $id > 0)));

        if (count($ids) > $limit) {
            throw ValidationException::withMessages(['data.product_ids' => __('collections.errors.too_many_products', ['max' => $limit])]);
        }

        $known = Product::query()->whereIn('id', $ids)->pluck('id')->map(fn ($id): int => (int) $id)->all();

        return array_values(array_intersect($ids, $known));
    }

    /**
     * CL-26. `$before` null = a new collection.
     *
     * @param  array{0: array<string, mixed>|null, 1: CollectionMode, 2: list<int>, 3: bool}|null  $before
     */
    private function journal(Collection $collection, ?array $before): void
    {
        if ($before === null) {
            $this->audit->record(AuditAction::CollectionCreated, subject: $collection);

            return;
        }

        if ($before[0] != $collection->rules || $before[1] !== $collection->mode || $before[2] !== $this->storedIds($collection)) {
            $this->audit->record(AuditAction::CollectionUpdated, subject: $collection);
        }

        if ($before[3] !== $collection->is_active) {
            $this->audit->record($collection->is_active ? AuditAction::CollectionEnabled : AuditAction::CollectionDisabled, subject: $collection);
        }
    }
}
