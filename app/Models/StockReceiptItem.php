<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\StockReceiptItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * RC-03: a line of a receipt. `total`, `applied_qty`, `prev_cost_price` and `new_cost_price` are written by the
 * receiving service (`forceFill`).
 *
 * @property int $id
 * @property int $receipt_id
 * @property int|null $product_id
 * @property int|null $variant_id
 * @property string $sku
 * @property string $name
 * @property string|null $variant_label
 * @property int $qty
 * @property string|null $price
 * @property string $total
 * @property int|null $applied_qty
 * @property string|null $prev_cost_price
 * @property string|null $new_cost_price
 * @property int $position
 */
class StockReceiptItem extends Model
{
    /** @use HasFactory<StockReceiptItemFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $fillable = ['receipt_id', 'product_id', 'variant_id', 'sku', 'name', 'variant_label', 'qty', 'price', 'position'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'receipt_id' => 'integer',
            'product_id' => 'integer',
            'variant_id' => 'integer',
            'qty' => 'integer',
            'price' => 'decimal:2',
            'total' => 'decimal:2',
            'applied_qty' => 'integer',
            'prev_cost_price' => 'decimal:2',
            'new_cost_price' => 'decimal:2',
            'position' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<StockReceipt, $this>
     */
    public function receipt(): BelongsTo
    {
        return $this->belongsTo(StockReceipt::class, 'receipt_id');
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
