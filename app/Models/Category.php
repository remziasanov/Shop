<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AgeRestriction;
use App\Enums\SalesMode;
use App\Observers\CategoryObserver;
use App\Services\Catalog\CategoryTree;
use Database\Factories\CategoryFactory;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * Catalog category (tree, max depth 4, materialized path).
 *
 * `path` is a string of ids "1/5/12/" whose last segment is the category itself; `depth` of a root is 1.
 * Both are maintained by {@see CategoryTree} through the observer, never set by hand.
 *
 * @property int $id
 * @property int|null $parent_id
 * @property string $name
 * @property string $slug
 * @property string|null $description
 * @property string|null $image_path
 * @property string|null $image_source_hash
 * @property bool $is_active
 * @property SalesMode|null $sales_mode
 * @property AgeRestriction|null $age_restriction own level only; the effective one comes from AgeRestrictionResolver
 * @property int $sort_order
 * @property int|null $default_weight_g WD-03: grams, for the products of the category and below
 * @property int|null $default_length_mm
 * @property int|null $default_width_mm
 * @property int|null $default_height_mm
 * @property int $depth
 * @property string $path
 * @property string|null $meta_title
 * @property string|null $meta_description
 * @property list<array<string, mixed>>|null $blocks_top page blocks above the products (PB-02), null = none
 * @property list<array<string, mixed>>|null $blocks_bottom page blocks below the products, null = none
 * @property-read Category|null $parent
 * @property-read Collection<int, Category> $children
 * @property-read Collection<int, Product> $products
 * @property-read Collection<int, CategoryFilter> $filters
 */
#[ObservedBy(CategoryObserver::class)]
class Category extends Model
{
    /** @use HasFactory<CategoryFactory> */
    use HasFactory;

    public const MAX_DEPTH = 4;

    /**
     * Moving a category rewrites `path`/`depth` of its descendants from the `updated` observer. Run the whole
     * save in one transaction, so a failed cascade rolls the parent change back instead of leaving descendants
     * with a stale path (joins an outer transaction when there is one).
     *
     * @param  array<string, mixed>  $options
     */
    public function save(array $options = []): bool
    {
        if (! $this->exists || ! $this->isDirty('parent_id')) {
            return parent::save($options);
        }

        return DB::transaction(fn (): bool => parent::save($options));
    }

    protected $fillable = [
        'parent_id',
        'name',
        'slug',
        'description',
        'image_path',
        'image_source_hash',
        'default_weight_g',
        'default_length_mm',
        'default_width_mm',
        'default_height_mm',
        'is_active',
        'sales_mode',
        'age_restriction',
        'sort_order',
        'meta_title',
        'meta_description',
        'blocks_top',
        'blocks_bottom',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sales_mode' => SalesMode::class,
            'age_restriction' => AgeRestriction::class,
            'default_weight_g' => 'integer',
            'default_length_mm' => 'integer',
            'default_width_mm' => 'integer',
            'default_height_mm' => 'integer',
            'sort_order' => 'integer',
            'depth' => 'integer',
            'blocks_top' => 'array',
            'blocks_bottom' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * Direct children in manual order.
     *
     * @return HasMany<Category, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('sort_order')->orderBy('id');
    }

    /**
     * Products placed directly in this category (not in subcategories).
     *
     * @return HasMany<Product, $this>
     */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /**
     * Own rows of the filter set (FL-05) in display order; an empty set means "inherited" (FL-06).
     *
     * @return HasMany<CategoryFilter, $this>
     */
    public function filters(): HasMany
    {
        return $this->hasMany(CategoryFilter::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * Only categories flagged active. Use {@see scopeVisible()} for storefront visibility (SF-16).
     *
     * @param  Builder<Category>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where($query->qualifyColumn('is_active'), true);
    }

    /**
     * Active categories whose ancestors are all active as well.
     *
     * @param  Builder<Category>  $query
     */
    public function scopeVisible(Builder $query): void
    {
        $query->whereIn($query->qualifyColumn('id'), app(CategoryTree::class)->visibleCategoryIds());
    }

    /**
     * Ids from the materialized path, root first, including the category itself.
     *
     * @return list<int>
     */
    public function pathIds(): array
    {
        return array_values(array_map('intval', array_filter(explode('/', $this->path), fn (string $s): bool => $s !== '')));
    }

    /**
     * Ancestors (root first, without the category itself) loaded through the materialized path.
     *
     * @return Collection<int, Category>
     */
    public function ancestors(): Collection
    {
        $ids = array_values(array_filter($this->pathIds(), fn (int $id): bool => $id !== $this->id));

        if ($ids === []) {
            return new Collection;
        }

        return self::query()->whereIn('id', $ids)->orderBy('depth')->get();
    }

    /**
     * Query of all descendants (children, grandchildren, …), without the category itself.
     *
     * @return Builder<Category>
     */
    public function descendants(): Builder
    {
        return self::query()
            ->where('path', 'like', $this->path.'%')
            ->where('id', '!=', $this->id);
    }
}
