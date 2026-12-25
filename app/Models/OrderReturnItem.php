<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ReturnDisposition;
use Database\Factories\OrderReturnItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * RT-04: a returned position of an order: quantity, what happens to it, the amount to pay back and the cost snapshot (the last two
 * are written by the return service with `forceFill`).
 *
 * @property int $id
 * @property int $return_id
 * @property int $order_item_id
 * @property int|null $product_id
 * @property int|null $variant_id
 * @property int $qty
 * @property ReturnDisposition $disposition
 * @property string $amount
 * @property string $calc_amount RT-10: the calculated amount, never reduced by hand
 * @property string|null $cost_price
 * @property int $restocked_qty
 */
class OrderReturnItem extends Model
{
    /** @use HasFactory<OrderReturnItemFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $attributes = ['amount' => '0.00', 'calc_amount' => '0.00', 'restocked_qty' => 0];

    protected $fillable = ['return_id', 'order_item_id', 'product_id', 'variant_id', 'qty', 'disposition'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'return_id' => 'integer',
            'order_item_id' => 'integer',
            'product_id' => 'integer',
            'variant_id' => 'integer',
            'qty' => 'integer',
            'disposition' => ReturnDisposition::class,
            'amount' => 'decimal:2',
            'calc_amount' => 'decimal:2',
            'cost_price' => 'decimal:2',
            'restocked_qty' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<OrderReturn, $this>
     */
    public function orderReturn(): BelongsTo
    {
        return $this->belongsTo(OrderReturn::class, 'return_id');
    }

    /**
     * @return BelongsTo<OrderItem, $this>
     */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }
}
