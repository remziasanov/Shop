<?php

declare(strict_types=1);

namespace App\Services\Integrations\Webhooks;

use App\Enums\WebhookEvent;
use App\Models\Order;
use App\Services\Integrations\OrderPayload;

/**
 * WH-03, WH-04: turns a committed change of a request into one message per address that asked for it. Nothing happens
 * while webhooks are off.
 */
final class OrderWebhooks
{
    public function __construct(
        private readonly WebhookFeatures $features,
        private readonly WebhookEndpointIndex $index,
        private readonly WebhookOutbox $outbox,
        private readonly OrderPayload $payload,
    ) {}

    /**
     * @param  array<string, mixed>  $extra  fields of this event only, such as `previous_status`
     */
    public function publish(WebhookEvent $event, Order $order, array $extra = []): void
    {
        if (! $this->features->enabled()) {
            return;
        }

        $endpoints = $this->index->subscribers($event, $order->type);

        if ($endpoints === []) {
            return;
        }

        // A fresh copy: the object of the event may hold the lines of before the change.
        $fresh = Order::withTrashed()->with($this->payload->relations())->whereKey($order->getKey())->first();

        if ($fresh === null) {
            return;
        }

        $built = [];

        foreach ($endpoints as $endpoint) {
            $contacts = $endpoint['with_contacts'];
            $data = ($built[(int) $contacts] ??= $this->data($fresh, $contacts)) + $extra;

            if ($event === WebhookEvent::OrderUpdated) {
                $this->outbox->replaceOrderUpdate($endpoint['id'], $fresh->id, $data);

                continue;
            }

            $this->outbox->add($endpoint['id'], $event, $data, $fresh->id);
        }
    }

    /**
     * The order representation, cut down until the message fits the size limit.
     *
     * @return array<string, mixed>
     */
    public function data(Order $order, bool $withContacts): array
    {
        $max = WebhookEnvelope::MAX_ITEMS;

        do {
            $data = $this->payload->build($order, $withContacts, $max);
            // The envelope around the data takes under a kilobyte.
            $fits = strlen((string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) <= WebhookEnvelope::MAX_BYTES - 1024;
            $max = intdiv(min($max, $order->trashed() ? 1 : $order->items->count()), 2);
        } while (! $fits && $max >= 1);

        return $data;
    }
}
