<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Stock\StockRow;
use Database\Factories\OrderItemComponentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * BN-32: snapshot of one component of a bundle line. Written by the order, stock and return services only, never
 * mass assigned.
 *
 * @property int $id
 * @property int $order_item_id
 * @property int|null $product_id
 * @property int|null $variant_id
 * @property string $sku
 * @property string $name
 * @property string|null $variant_label
 * @property string $unit
 * @property int $unit_qty units in one bundle
 * @property int $qty = unit_qty x quantity of the line
 * @property string $amount the share of the line total (BN-33)
 * @property string|null $cost_price
 * @property int $stock_applied_qty
 * @property int $returned_qty
 * @property int $position
 */
class OrderItemComponent extends Model implements StockRow
{
    /** @use HasFactory<OrderItemComponentFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $attributes = ['stock_applied_qty' => 0, 'returned_qty' => 0];

    /** @var list<string> nothing is mass assignable */
    protected $fillable = [];

    protected $hidden = ['cost_price'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'unit_qty' => 'integer',
            'qty' => 'integer',
            'amount' => 'decimal:2',
            'cost_price' => 'decimal:2',
            'stock_applied_qty' => 'integer',
            'returned_qty' => 'integer',
            'position' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<OrderItem, $this>
     */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }

    public function stockRowProductId(): ?int
    {
        return $this->product_id;
    }

    public function stockRowVariantId(): ?int
    {
        return $this->variant_id;
    }

    public function stockRowVariantLabel(): ?string
    {
        return $this->variant_label;
    }

    public function stockRowQty(): int
    {
        return $this->qty;
    }

    public function stockRowApplied(): int
    {
        return $this->stock_applied_qty;
    }

    /** In memory: StockService writes the rows of an operation together (NF-141). */
    public function markStockApplied(int $qty): void
    {
        $this->stock_applied_qty = $qty;
    }

    public function displayName(): string
    {
        return $this->variant_label !== null && $this->variant_label !== '' ? $this->name.' ('.$this->variant_label.')' : $this->name;
    }
}
