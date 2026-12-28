<?php

declare(strict_types=1);

use App\Enums\WebhookEvent;
use App\Jobs\CollectStockWebhooks;
use App\Jobs\DeliverWebhook;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\Import\HostResolver;
use App\Services\Integrations\Webhooks\WebhookEndpointIndex;
use App\Settings\IntegrationSettings;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeHostResolver;

/**
 * Webhooks switched on, no real queue, no real DNS and no real network.
 *
 * @param  array<string, mixed>  $values
 */
function webhooksOn(array $values = []): IntegrationSettings
{
    Queue::fake();
    Http::preventStrayRequests();
    app()->instance(HostResolver::class, new FakeHostResolver);
    $settings = app(IntegrationSettings::class);

    foreach (array_merge(['webhooks_enabled' => true, 'webhooks_seen' => true], $values) as $name => $value) {
        $settings->{$name} = $value;
    }

    $settings->save();

    return $settings;
}

/**
 * @param  list<WebhookEvent>|null  $events
 * @param  array<string, mixed>  $attributes
 */
function webhookEndpoint(?array $events = null, array $attributes = []): WebhookEndpoint
{
    $events ??= [WebhookEvent::OrderCreated, WebhookEvent::OrderStatusChanged, WebhookEvent::OrderUpdated, WebhookEvent::StockChanged];
    $endpoint = WebhookEndpoint::factory()->make();
    $endpoint->forceFill(array_merge(['events' => array_map(fn (WebhookEvent $event): string => $event->value, $events)], $attributes))->save();
    WebhookEndpointIndex::forget();

    return $endpoint;
}

function runDelivery(WebhookDelivery|int $delivery): WebhookDelivery
{
    $id = $delivery instanceof WebhookDelivery ? $delivery->id : $delivery;
    app()->call([new DeliverWebhook($id), 'handle']);

    return WebhookDelivery::query()->findOrFail($id);
}

function collectStock(): void
{
    app()->call([new CollectStockWebhooks, 'handle']);
}

/** A waiting message that is due now. */
function pendingDelivery(WebhookEndpoint $endpoint, array $attributes = []): WebhookDelivery
{
    return WebhookDelivery::factory()->create(array_merge(['webhook_endpoint_id' => $endpoint->id, 'next_attempt_at' => now()], $attributes));
}
