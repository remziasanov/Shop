<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\LoyaltyOperation;
use Carbon\CarbonInterface;
use Database\Factories\LoyaltyLotFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * LP-02: points of one accrual with their own term.
 *
 * @property int $id
 * @property int $customer_id
 * @property int|null $order_id
 * @property LoyaltyOperation $source
 * @property int $amount
 * @property int $remaining
 * @property CarbonInterface $available_at
 * @property CarbonInterface|null $activated_at
 * @property CarbonInterface|null $expires_at
 * @property CarbonInterface|null $closed_at
 */
class LoyaltyLot extends Model
{
    /** @use HasFactory<LoyaltyLotFactory> */
    use HasFactory;

    protected $fillable = ['customer_id', 'order_id', 'source', 'amount', 'remaining', 'available_at', 'activated_at', 'expires_at', 'closed_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => LoyaltyOperation::class,
            'amount' => 'integer',
            'remaining' => 'integer',
            'available_at' => 'datetime',
            'activated_at' => 'datetime',
            'expires_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
