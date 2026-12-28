<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEvent;
use App\Enums\WebhookFailure;
use Carbon\CarbonInterface;
use Database\Factories\WebhookDeliveryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * WH-02, WH-07: one message of an address. The body may hold customer contacts and is erased after delivery (WH-12).
 *
 * @property int $id
 * @property int $webhook_endpoint_id
 * @property WebhookEvent $event
 * @property string $event_uuid
 * @property string|null $subject_type
 * @property int|null $subject_id
 * @property string|null $payload
 * @property string $payload_sha256
 * @property int $payload_bytes
 * @property WebhookDeliveryStatus $status
 * @property int $attempts
 * @property CarbonInterface|null $next_attempt_at
 * @property int|null $last_http_status
 * @property WebhookFailure|null $last_error
 * @property int|null $duration_ms
 * @property CarbonInterface|null $sent_at
 * @property CarbonInterface $created_at
 * @property CarbonInterface $updated_at
 */
#[Fillable(['webhook_endpoint_id', 'event', 'event_uuid', 'subject_type', 'subject_id', 'payload', 'payload_sha256', 'payload_bytes', 'status', 'next_attempt_at'])]
#[Hidden(['payload'])]
class WebhookDelivery extends Model
{
    /** @use HasFactory<WebhookDeliveryFactory> */
    use HasFactory;

    protected $attributes = ['attempts' => 0];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'webhook_endpoint_id' => 'integer',
            'event' => WebhookEvent::class,
            'subject_id' => 'integer',
            'payload_bytes' => 'integer',
            'status' => WebhookDeliveryStatus::class,
            'attempts' => 'integer',
            'next_attempt_at' => 'datetime',
            'last_http_status' => 'integer',
            'last_error' => WebhookFailure::class,
            'duration_ms' => 'integer',
            'sent_at' => 'datetime',
        ];
    }

    /**
     * The order the message is about (`subject_type` = order), deleted ones included.
     *
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'subject_id')->withTrashed();
    }

    /**
     * @return BelongsTo<WebhookEndpoint, $this>
     */
    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(WebhookEndpoint::class, 'webhook_endpoint_id');
    }
}
