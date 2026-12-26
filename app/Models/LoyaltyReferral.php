<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ReferralReject;
use App\Enums\ReferralStatus;
use Carbon\CarbonInterface;
use Database\Factories\LoyaltyReferralFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * LP-39: one invitation; a customer is a friend at most once.
 *
 * @property int $id
 * @property int $referrer_id
 * @property int $friend_id
 * @property ReferralStatus $status
 * @property ReferralReject|null $reject_reason
 * @property int|null $order_id
 * @property int $friend_points
 * @property int $referrer_points
 * @property string|null $friend_phone_hash
 * @property string|null $review_flags
 * @property CarbonInterface|null $qualified_at
 * @property CarbonInterface|null $rewarded_at
 * @property int|null $decided_by_user_id
 */
class LoyaltyReferral extends Model
{
    /** @use HasFactory<LoyaltyReferralFactory> */
    use HasFactory;

    protected $fillable = ['referrer_id', 'friend_id', 'status', 'reject_reason', 'order_id', 'friend_points', 'referrer_points', 'friend_phone_hash', 'review_flags', 'qualified_at', 'rewarded_at', 'decided_by_user_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ReferralStatus::class,
            'reject_reason' => ReferralReject::class,
            'friend_points' => 'integer',
            'referrer_points' => 'integer',
            'qualified_at' => 'datetime',
            'rewarded_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function referrer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'referrer_id');
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function friend(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'friend_id');
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
