<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DiscountRuleType;
use Database\Factories\OrderDiscountFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * DS-18: the snapshot of one automatic discount rule applied to an order. Written by the order services only.
 *
 * @property int $id
 * @property int $order_id
 * @property int|null $discount_rule_id
 * @property string $name the public name at the moment of the order
 * @property DiscountRuleType $type
 * @property string $value the parameter of the rule (decimal string)
 * @property string $amount the discount given (decimal string)
 * @property int $position
 * @property int|null $units discounted units of a «together» rule (BT-11)
 */
class OrderDiscount extends Model
{
    /** @use HasFactory<OrderDiscountFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $fillable = ['order_id', 'discount_rule_id', 'name', 'type', 'value', 'amount', 'position', 'units'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'order_id' => 'integer',
            'discount_rule_id' => 'integer',
            'type' => DiscountRuleType::class,
            'value' => 'decimal:2',
            'amount' => 'decimal:2',
            'position' => 'integer',
            'units' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<DiscountRule, $this>
     */
    public function rule(): BelongsTo
    {
        return $this->belongsTo(DiscountRule::class, 'discount_rule_id');
    }
}
