<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ReturnReason;
use App\Enums\StockDocumentStatus;
use Carbon\CarbonInterface;
use Database\Factories\OrderReturnFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * RT-03: a return of a completed order. State, number, amounts, `refund_payment_id` and `posted_*` are written by the
 * return service only. It keeps no name or contacts of the buyer (RT-24).
 *
 * @property int $id
 * @property string $number
 * @property int $order_id
 * @property StockDocumentStatus $status
 * @property ReturnReason $reason
 * @property string|null $reason_comment
 * @property string $goods_amount
 * @property string $delivery_refund
 * @property string $refund_amount
 * @property int|null $refund_payment_id
 * @property int|null $created_by_user_id
 * @property int|null $posted_by_user_id
 * @property CarbonInterface|null $posted_at
 * @property int|null $cancelled_by_user_id
 * @property CarbonInterface|null $cancelled_at
 * @property string|null $cancel_reason
 * @property int $version
 * @property CarbonInterface|null $created_at
 * @property Order $order
 * @property Collection<int, OrderReturnItem> $items
 * @property string $certificate_refund GC-22
 * @property int $points_restored
 * @property int $points_revoked
 */
class OrderReturn extends Model
{
    /** @use HasFactory<OrderReturnFactory> */
    use HasFactory;

    /** Column defaults, so a new model reads them before it is reloaded. */
    protected $attributes = ['status' => 'draft', 'goods_amount' => '0.00', 'delivery_refund' => '0.00', 'refund_amount' => '0.00', 'version' => 1];

    protected $fillable = ['order_id', 'reason', 'reason_comment'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'certificate_refund' => 'decimal:2',
            'points_restored' => 'integer',
            'points_revoked' => 'integer',
            'order_id' => 'integer',
            'status' => StockDocumentStatus::class,
            'reason' => ReturnReason::class,
            'goods_amount' => 'decimal:2',
            'delivery_refund' => 'decimal:2',
            'refund_amount' => 'decimal:2',
            'refund_payment_id' => 'integer',
            'posted_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class)->withTrashed();
    }

    /**
     * @return HasMany<OrderReturnItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(OrderReturnItem::class, 'return_id')->orderBy('id');
    }

    /**
     * @return BelongsTo<OrderPayment, $this>
     */
    public function refundPayment(): BelongsTo
    {
        return $this->belongsTo(OrderPayment::class, 'refund_payment_id');
    }

    /** RT-13: the refund operation that is not voided, or null («не возвращены»). Uses the loaded relation. */
    public function activeRefund(): ?OrderPayment
    {
        $payment = $this->refundPayment;

        return $payment === null || $payment->voided_at !== null ? null : $payment;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function postedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by_user_id');
    }
}
