<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\PriceListItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * CP-02: one row of a price list; `min_qty` 1 is the price from one piece, a larger one is a tier.
 *
 * @property int $id
 * @property int $price_list_id
 * @property int $product_id
 * @property int|null $variant_id
 * @property int $variant_key COALESCE(variant_id, 0), as in product_price_tiers
 * @property int $min_qty
 * @property string $price
 */
#[Fillable(['price_list_id', 'product_id', 'variant_id', 'min_qty', 'price'])]
class PriceListItem extends Model
{
    /** @use HasFactory<PriceListItemFactory> */
    use HasFactory;

    protected $attributes = ['min_qty' => 1];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price_list_id' => 'integer',
            'product_id' => 'integer',
            'variant_id' => 'integer',
            'variant_key' => 'integer',
            'min_qty' => 'integer',
            'price' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (PriceListItem $row): void {
            $row->variant_key = $row->variant_id === null ? 0 : (int) $row->variant_id;
        });
    }

    /**
     * @return BelongsTo<PriceList, $this>
     */
    public function priceList(): BelongsTo
    {
        return $this->belongsTo(PriceList::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<ProductVariant, $this>
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }
}
