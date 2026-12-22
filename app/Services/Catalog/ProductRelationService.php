<?php

declare(strict_types=1);

namespace App\Services\Catalog;

use App\Enums\AuditAction;
use App\Enums\ProductRelationType;
use App\Exceptions\ProductRelationException;
use App\Models\Product;
use App\Models\ProductRelation;
use App\Services\Users\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * Manual links between products (RL-02, RL-03): one row per direction, at most {@see LIMIT} of a type.
 */
final class ProductRelationService
{
    public const LIMIT = 12;

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @return list<int> related product ids of the type in their order
     */
    public function relatedIds(Product $product, ProductRelationType $type): array
    {
        return ProductRelation::query()
            ->where('product_id', $product->id)
            ->where('type', $type->value)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->pluck('related_product_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Replaces the links of one type by the given list, in its order. With `$bothWays` every related product also gets
     * the link back (appended), unless it has it already or its list of the type is full. Removing a link never touches
     * the opposite direction.
     *
     * @param  list<int>  $relatedIds
     *
     * @throws ProductRelationException on a link to itself or too many links
     */
    public function sync(Product $product, ProductRelationType $type, array $relatedIds, bool $bothWays = false): void
    {
        $relatedIds = array_values(array_unique(array_map('intval', $relatedIds)));

        if (in_array($product->id, $relatedIds, true)) {
            throw new ProductRelationException(__('related.errors.self'));
        }

        if (count($relatedIds) > self::LIMIT) {
            throw new ProductRelationException(__('related.errors.limit', ['limit' => self::LIMIT]));
        }

        DB::transaction(function () use ($product, $type, $relatedIds, $bothWays): void {
            // Locked in id order: two cards linked to each other at once cannot deadlock or pass the limit.
            $existing = Product::withTrashed()
                ->whereKey([$product->id, ...$relatedIds])
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all();

            $relatedIds = array_values(array_intersect($relatedIds, $existing));
            $changed = false;

            if ($this->relatedIds($product, $type) !== $relatedIds) {
                ProductRelation::query()->where('product_id', $product->id)->where('type', $type->value)->delete();

                foreach ($relatedIds as $order => $relatedId) {
                    $this->create($product->id, $relatedId, $type, $order);
                }

                $changed = true;
            }

            $reversed = [];

            if ($bothWays) {
                foreach ($relatedIds as $relatedId) {
                    if ($this->addReverse($relatedId, $product->id, $type)) {
                        $reversed[] = $relatedId;
                        $changed = true;
                    }
                }
            }

            if ($changed) {
                $this->audit->record(AuditAction::ProductRelationsChanged, null, $product, [
                    'type' => $type->value,
                    'related' => $relatedIds,
                    'reversed' => $reversed,
                ]);
                CatalogVersion::bump();
                DB::afterCommit(static fn () => CatalogVersion::bump());
            }
        });
    }

    /**
     * RL-03: a duplicated product links to the same products. Links pointing to the source are not copied.
     */
    public function copy(Product $source, Product $copy): void
    {
        foreach (ProductRelation::query()->where('product_id', $source->id)->orderBy('id')->get() as $relation) {
            $this->create($copy->id, $relation->related_product_id, $relation->type, $relation->sort_order);
        }
    }

    private function addReverse(int $productId, int $relatedId, ProductRelationType $type): bool
    {
        $links = ProductRelation::query()->where('product_id', $productId)->where('type', $type->value);

        if ((clone $links)->where('related_product_id', $relatedId)->exists() || (clone $links)->count() >= self::LIMIT) {
            return false;
        }

        $last = (clone $links)->max('sort_order');
        $this->create($productId, $relatedId, $type, $last === null ? 0 : (int) $last + 1);

        return true;
    }

    private function create(int $productId, int $relatedId, ProductRelationType $type, int $order): void
    {
        ProductRelation::query()->create([
            'product_id' => $productId,
            'related_product_id' => $relatedId,
            'type' => $type,
            'sort_order' => $order,
        ]);
    }
}
