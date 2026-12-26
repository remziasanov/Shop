<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\BundleChoiceMode;
use Database\Factories\BundleItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * BN-03: one row of a bundle composition. Written by {@see BundleEditor} only.
 *
 * @property int $id
 * @property int $bundle_id
 * @property int $product_id
 * @property int|null $variant_id
 * @property int $variant_key
 * @property int $qty
 * @property int $sort_order
 * @property BundleChoiceMode $choice BN-57: whether the buyer picks the variant
 * @property-read Product $product
 * @property-read ProductVariant|null $variant
 */
class BundleItem extends Model
{
    /** @use HasFactory<BundleItemFactory> */
    use HasFactory;

    public $timestamps = false;

    /**
     * Not a column: the variants of a `list` row, read from `bundle_item_variants` or set from the form. Null until
     * read; a `list` row without them allows nothing.
     *
     * @var list<int>|null
     */
    public ?array $choiceList = null;

    protected $attributes = ['choice' => 'none'];

    protected $fillable = ['bundle_id', 'product_id', 'variant_id', 'variant_key', 'qty', 'sort_order'];

    /**
     * The row as the composition form and {@see BundleEditor} know it.
     *
     * @return array<string, mixed>
     */
    public function formRow(): array
    {
        if (! $this->choice->isOpen()) {
            return ['unit' => $this->variant_id === null ? 'p:'.$this->product_id : 'v:'.$this->variant_id, 'qty' => $this->qty];
        }

        return ['unit' => 'c:'.$this->product_id, 'qty' => $this->qty, 'choice' => $this->choice->value,
            ...($this->choice === BundleChoiceMode::List ? ['variants' => $this->choiceList ?? []] : [])];
    }

    /**
     * @return HasMany<BundleItemVariant, $this>
     */
    public function allowedVariants(): HasMany
    {
        return $this->hasMany(BundleItemVariant::class, 'bundle_item_id')->orderBy('id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['bundle_id' => 'integer', 'product_id' => 'integer', 'variant_id' => 'integer', 'variant_key' => 'integer', 'qty' => 'integer', 'sort_order' => 'integer', 'choice' => BundleChoiceMode::class];
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function bundle(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'bundle_id');
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /**
     * @return BelongsTo<ProductVariant, $this>
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class)->withTrashed();
    }
}
