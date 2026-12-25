<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\MarketingChannel;
use App\Enums\MarketingMessageKind;
use App\Enums\MarketingMessageStatus;
use App\Enums\MarketingSkipReason;
use Carbon\CarbonInterface;
use Database\Factories\MarketingMessageFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A row of the outbox (ML-01): no address, name or text. The delivery columns are written by the sending services only (forceFill).
 *
 * @property int $id
 * @property MarketingMessageKind $kind
 * @property MarketingChannel $channel
 * @property int $customer_id
 * @property int|null $mailing_id
 * @property string|null $subject_type
 * @property int|null $subject_id
 * @property int|null $promo_code_id
 * @property string $dedupe_key
 * @property int $priority
 * @property MarketingMessageStatus $status
 * @property MarketingSkipReason|null $skip_reason
 * @property int $attempts
 * @property CarbonInterface|null $not_before
 * @property CarbonInterface|null $claimed_at
 * @property CarbonInterface|null $send_started_at
 * @property CarbonInterface|null $sent_at
 * @property string|null $error
 * @property int|null $order_id
 * @property CarbonInterface|null $created_at
 * @property-read Customer|null $customer
 * @property-read Mailing|null $mailing
 */
class MarketingMessage extends Model
{
    /** @use HasFactory<MarketingMessageFactory> */
    use HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = ['status' => 'queued', 'attempts' => 0, 'priority' => 1];

    protected $fillable = [
        'kind',
        'channel',
        'customer_id',
        'mailing_id',
        'subject_type',
        'subject_id',
        'promo_code_id',
        'dedupe_key',
        'priority',
        'not_before',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => MarketingMessageKind::class,
            'channel' => MarketingChannel::class,
            'customer_id' => 'integer',
            'mailing_id' => 'integer',
            'subject_id' => 'integer',
            'promo_code_id' => 'integer',
            'priority' => 'integer',
            'status' => MarketingMessageStatus::class,
            'skip_reason' => MarketingSkipReason::class,
            'attempts' => 'integer',
            'not_before' => 'datetime',
            'claimed_at' => 'datetime',
            'send_started_at' => 'datetime',
            'sent_at' => 'datetime',
            'order_id' => 'integer',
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
     * @return BelongsTo<Mailing, $this>
     */
    public function mailing(): BelongsTo
    {
        return $this->belongsTo(Mailing::class);
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
