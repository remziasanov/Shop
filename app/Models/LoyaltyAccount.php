<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\LoyaltyAccountFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * LP-02: the points account of a customer; the cached sum of the journal (LoyaltyLedger, part 2).
 *
 * @property int $id
 * @property int $customer_id
 * @property int $balance
 * @property int $pending
 * @property int $debt
 * @property int $earned_total
 * @property int $spent_total
 * @property CarbonInterface|null $expiry_notified_at
 */
class LoyaltyAccount extends Model
{
    /** @use HasFactory<LoyaltyAccountFactory> */
    use HasFactory;

    protected $fillable = ['customer_id', 'balance', 'pending', 'debt', 'earned_total', 'spent_total', 'expiry_notified_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'balance' => 'integer',
            'pending' => 'integer',
            'debt' => 'integer',
            'earned_total' => 'integer',
            'spent_total' => 'integer',
            'expiry_notified_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
