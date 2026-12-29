<?php

declare(strict_types=1);

namespace App\Services\Integrations\Webhooks;

use App\Enums\WebhookDeliveryStatus;
use App\Models\WebhookDelivery;

/**
 * WH-12: what may stay of a finished message. A body with customer contacts is erased (hash and size stay).
 */
final class WebhookPayloads
{
    public static function eraseContacts(int $deliveryId): void
    {
        $payload = WebhookDelivery::query()->whereKey($deliveryId)->value('payload');

        if (WebhookEnvelope::hasContacts(is_string($payload) ? $payload : null)) {
            WebhookDelivery::query()->whereKey($deliveryId)->update(['payload' => null]);
        }
    }

    /**
     * Cancel every waiting message of an address (only when the address is disabled, WH-08).
     */
    public static function cancelPending(int $endpointId): void
    {
        WebhookDelivery::query()
            ->where('webhook_endpoint_id', $endpointId)
            ->where('status', WebhookDeliveryStatus::Pending->value)
            ->select(['id', 'payload'])
            ->chunkById(200, function ($deliveries): void {
                $withContacts = [];

                foreach ($deliveries as $delivery) {
                    if (WebhookEnvelope::hasContacts($delivery->payload)) {
                        $withContacts[] = $delivery->id;
                    }
                }

                if ($withContacts !== []) {
                    WebhookDelivery::query()->whereKey($withContacts)->update(['payload' => null]);
                }

                WebhookDelivery::query()->whereKey($deliveries->pluck('id')->all())
                    ->update(['status' => WebhookDeliveryStatus::Cancelled->value, 'next_attempt_at' => null, 'updated_at' => now()]);
            });
    }
}
