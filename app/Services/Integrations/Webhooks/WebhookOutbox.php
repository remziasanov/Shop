<?php

declare(strict_types=1);

namespace App\Services\Integrations\Webhooks;

use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEvent;
use App\Jobs\DeliverWebhook;
use App\Models\WebhookDelivery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * WH-07: writes the message rows and queues their delivery; keeps the waiting queue of an address within its limit
 * (WH-09).
 */
final class WebhookOutbox
{
    public const MAX_PENDING = 2000;

    private const OVERFLOW_HOURS = 24;

    public static function overflowKey(int $endpointId): string
    {
        return 'webhooks:overflow:'.$endpointId;
    }

    /** WH-09: events that can be skipped (the receiver catches up through the API) are not created past the limit. */
    public function overflowed(int $endpointId): bool
    {
        $full = WebhookDelivery::query()
            ->where('webhook_endpoint_id', $endpointId)
            ->where('status', WebhookDeliveryStatus::Pending->value)
            ->orderBy('id')
            ->offset(self::MAX_PENDING - 1)
            ->limit(1)
            ->exists();

        if ($full) {
            Cache::put(self::overflowKey($endpointId), true, now()->addHours(self::OVERFLOW_HOURS));
        }

        return $full;
    }

    /**
     * @param  array<string, mixed>  $data  the `data` of the envelope
     */
    public function add(int $endpointId, WebhookEvent $event, array $data, ?int $orderId = null): WebhookDelivery
    {
        $uuid = (string) Str::uuid();
        $body = WebhookEnvelope::encode($uuid, $event, $data);

        $delivery = WebhookDelivery::query()->create([
            'webhook_endpoint_id' => $endpointId,
            'event' => $event,
            'event_uuid' => $uuid,
            'subject_type' => $orderId === null ? null : 'order',
            'subject_id' => $orderId,
            'payload' => $body,
            'payload_sha256' => hash('sha256', $body),
            'payload_bytes' => strlen($body),
            'status' => WebhookDeliveryStatus::Pending,
            'next_attempt_at' => now(),
        ]);

        DeliverWebhook::dispatch($delivery->id);

        return $delivery;
    }

    /**
     * WH-03: a waiting `order.updated` of the same order and address is replaced by the fresh one. One never tried keeps
     * its id (the receiver has not seen it); one already tried is cancelled, because its id must keep its body.
     *
     * @param  array<string, mixed>  $data
     */
    public function replaceOrderUpdate(int $endpointId, int $orderId, array $data): void
    {
        $waiting = WebhookDelivery::query()
            ->where('webhook_endpoint_id', $endpointId)
            ->where('subject_type', 'order')
            ->where('subject_id', $orderId)
            ->where('event', WebhookEvent::OrderUpdated->value)
            ->where('status', WebhookDeliveryStatus::Pending->value)
            ->orderByDesc('id')
            ->first();

        if ($waiting === null) {
            if (! $this->overflowed($endpointId)) {
                $this->add($endpointId, WebhookEvent::OrderUpdated, $data, $orderId);
            }

            return;
        }

        $body = WebhookEnvelope::encode($waiting->event_uuid, WebhookEvent::OrderUpdated, $data);

        // Nothing to replace. MySQL also counts an update that changes nothing as no row, which would read as «already
        // tried» below.
        if ($waiting->attempts === 0 && hash('sha256', $body) === $waiting->payload_sha256) {
            return;
        }

        $replaced = WebhookDelivery::query()->whereKey($waiting->id)
            ->where('status', WebhookDeliveryStatus::Pending->value)
            ->where('attempts', 0)
            ->update(['payload' => $body, 'payload_sha256' => hash('sha256', $body), 'payload_bytes' => strlen($body), 'updated_at' => now()]);

        if ($replaced === 0) {
            WebhookDelivery::query()->whereKey($waiting->id)->where('status', WebhookDeliveryStatus::Pending->value)
                ->update(['status' => WebhookDeliveryStatus::Cancelled->value, 'next_attempt_at' => null, 'updated_at' => now()]);
            WebhookPayloads::eraseContacts($waiting->id);
            $this->add($endpointId, WebhookEvent::OrderUpdated, $data, $orderId);
        }
    }
}
