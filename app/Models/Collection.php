<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CatalogSort;
use App\Enums\CollectionMode;
use App\Models\Concerns\HasGroupVisibility;
use App\Observers\CollectionObserver;
use Database\Factories\CollectionFactory;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * Collection of products with its own page (CL-02, CL-27). `period_announced` is written by `shop:content` only.
 * `default_sort` holds a {@see CatalogSort} value or `manual` («Порядок подборки»).
 *
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string|null $summary
 * @property string|null $description
 * @property string|null $image_path
 * @property CollectionMode $mode
 * @property array<string, mixed>|null $rules
 * @property string $default_sort
 * @property int|null $filter_category_id
 * @property bool $is_active
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 * @property string|null $period_announced
 * @property bool $in_index
 * @property int $sort_order
 * @property list<int>|null $visible_group_ids
 * @property list<array<string, mixed>>|null $blocks_top
 * @property list<array<string, mixed>>|null $blocks_bottom
 * @property bool $noindex
 * @property string|null $meta_title
 * @property string|null $meta_description
 */
#[ObservedBy(CollectionObserver::class)]
class Collection extends Model
{
    /** @use HasFactory<CollectionFactory> */
    use HasFactory;

    use HasGroupVisibility;

    protected $fillable = [
        'name',
        'slug',
        'summary',
        'description',
        'image_path',
        'mode',
        'rules',
        'default_sort',
        'filter_category_id',
        'is_active',
        'starts_at',
        'ends_at',
        'in_index',
        'sort_order',
        'visible_group_ids',
        'blocks_top',
        'blocks_bottom',
        'noindex',
        'meta_title',
        'meta_description',
    ];

    protected $attributes = ['mode' => 'manual', 'default_sort' => 'default', 'is_active' => false, 'in_index' => true, 'noindex' => false, 'sort_order' => 0];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'mode' => CollectionMode::class,
            'rules' => 'array',
            'is_active' => 'boolean',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'in_index' => 'boolean',
            'sort_order' => 'integer',
            'visible_group_ids' => 'array',
            'blocks_top' => 'array',
            'blocks_bottom' => 'array',
            'noindex' => 'boolean',
        ];
    }

    /** CL-09: where «now» is against the period: `pending`, `current`, `ended`; null without a period. */
    public function periodState(): ?string
    {
        return match (true) {
            $this->starts_at === null && $this->ends_at === null => null,
            $this->starts_at !== null && $this->starts_at->isFuture() => 'pending',
            $this->ends_at !== null && $this->ends_at->lt(now()) => 'ended',
            default => 'current',
        };
    }

    /** @return BelongsTo<Category, $this> */
    public function filterCategory(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'filter_category_id');
    }

    /**
     * Products of a manual collection in the saved order.
     *
     * @return BelongsToMany<Product, $this>
     */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'collection_products')->withPivot('sort_order')->orderByPivot('sort_order');
    }
}
