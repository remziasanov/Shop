<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\BundleItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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
 * @property-read Product $product
 * @property-read ProductVariant|null $variant
 */
class BundleItem extends Model
{
    /** @use HasFactory<BundleItemFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $fillable = ['bundle_id', 'product_id', 'variant_id', 'variant_key', 'qty', 'sort_order'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['bundle_id' => 'integer', 'product_id' => 'integer', 'variant_id' => 'integer', 'variant_key' => 'integer', 'qty' => 'integer', 'sort_order' => 'integer'];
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
