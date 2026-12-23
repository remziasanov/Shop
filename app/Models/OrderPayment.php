<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PaymentKind;
use App\Enums\StatusChangeSource;
use Carbon\CarbonInterface;
use Database\Factories\OrderPaymentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * PS-02: one operation of the payment journal. Rows are never edited or deleted; a wrong one is voided
 * (`voided_at`, written by PaymentLedger only) and then left out of the sums.
 *
 * @property int $id
 * @property int $order_id
 * @property PaymentKind $kind
 * @property string $amount decimal string, above zero
 * @property string|null $method
 * @property CarbonInterface $paid_at when the money was received or returned
 * @property string|null $comment
 * @property int|null $user_id
 * @property StatusChangeSource $source
 * @property CarbonInterface|null $voided_at
 * @property int|null $voided_by_user_id
 * @property CarbonInterface|null $created_at
 * @property-read Order $order
 * @property-read User|null $user
 */
class OrderPayment extends Model
{
    /** @use HasFactory<OrderPaymentFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = ['order_id', 'kind', 'amount', 'method', 'paid_at', 'comment', 'user_id', 'source'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => PaymentKind::class,
            'amount' => 'decimal:2',
            'paid_at' => 'datetime',
            'user_id' => 'integer',
            'source' => StatusChangeSource::class,
            'voided_at' => 'datetime',
            'voided_by_user_id' => 'integer',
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
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
