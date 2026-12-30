<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\LoyaltyOperation;
use Carbon\CarbonInterface;
use Database\Factories\LoyaltyTransactionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * LP-02: the append-only points journal.
 *
 * @property int $id
 * @property int $customer_id
 * @property LoyaltyOperation $kind
 * @property int $points
 * @property int $total_after
 * @property int|null $order_id
 * @property int|null $order_return_id
 * @property int|null $lot_id
 * @property string|null $lots
 * @property string|null $base
 * @property string|null $percent
 * @property string|null $multiplier
 * @property int|null $user_id
 * @property string|null $comment
 * @property CarbonInterface $created_at
 */
class LoyaltyTransaction extends Model
{
    /** @use HasFactory<LoyaltyTransactionFactory> */
    use HasFactory;

    public $timestamps = false;

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('The points journal is append-only (LP-02).');
        });
        static::deleting(function (): never {
            throw new LogicException('The points journal is append-only (LP-02).');
        });
    }

    protected $fillable = ['customer_id', 'kind', 'points', 'total_after', 'order_id', 'order_return_id', 'lot_id', 'lots', 'base', 'percent', 'multiplier', 'user_id', 'comment', 'created_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => LoyaltyOperation::class,
            'points' => 'integer',
            'total_after' => 'integer',
            'base' => 'decimal:2',
            'percent' => 'decimal:2',
            'multiplier' => 'decimal:2',
            'created_at' => 'datetime',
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
     * The lot of the row: an expiry names no order itself, its lot does.
     *
     * @return BelongsTo<LoyaltyLot, $this>
     */
    public function lot(): BelongsTo
    {
        return $this->belongsTo(LoyaltyLot::class, 'lot_id');
    }

    /** The order of the row, or of the lot it is about; load `order` and `lot.order` first. */
    public function shownOrder(): ?Order
    {
        return $this->order_id === null ? $this->lot?->order : $this->order;
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
