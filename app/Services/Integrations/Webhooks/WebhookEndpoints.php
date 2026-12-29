<?php

declare(strict_types=1);

namespace App\Services\Integrations\Webhooks;

use App\Enums\AuditAction;
use App\Enums\OrderType;
use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEvent;
use App\Exceptions\OutboundUrlException;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\Integrations\OutboundUrlGuard;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use App\Settings\IntegrationSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * WH-02, WH-11: the only writer of webhook addresses and their secrets. Every action needs `webhooks.manage`
 * (RB-11: checked here, not in forms).
 */
final class WebhookEndpoints
{
    public const LIMIT = 10;

    /** WH-05: how long the previous secret still signs after a rotation. */
    public const OVERLAP_HOURS = 24;

    /** Events an address can choose (`ping` is the test, `automation.fired` comes with the rules of part 4). */
    public const SELECTABLE_EVENTS = [WebhookEvent::OrderCreated, WebhookEvent::OrderStatusChanged, WebhookEvent::OrderUpdated, WebhookEvent::StockChanged];

    public function __construct(
        private readonly PermissionService $permissions,
        private readonly AuditLogger $audit,
        private readonly OutboundUrlGuard $guard,
        private readonly WebhookSender $sender,
        private readonly WebhookBreaker $breaker,
        private readonly WebhookOutbox $outbox,
        private readonly OrderWebhooks $orders,
        private readonly WebhookDeliverer $deliverer,
    ) {}

    /**
     * @param  array<string, mixed>  $data  name, url, events, request_types, is_active
     * @return array{0: WebhookEndpoint, 1: string} the address and its secret, shown once
     */
    public function create(User $actor, #[SensitiveParameter] array $data): array
    {
        $this->authorize($actor);

        if (WebhookEndpoint::query()->count() >= self::LIMIT) {
            $this->fail('name', __('integrations.webhooks.errors.limit', ['limit' => self::LIMIT]));
        }

        $values = $this->validate($data);
        $secret = WebhookSigner::newSecret();

        $endpoint = DB::transaction(function () use ($actor, $values, $secret): WebhookEndpoint {
            $endpoint = new WebhookEndpoint;
            $endpoint->forceFill($values + ['secret' => $secret, 'created_by_user_id' => $actor->id])->save();
            $this->record(AuditAction::WebhookCreated, $actor, $endpoint, ['events' => $values['events']]);

            return $endpoint;
        });

        WebhookEndpointIndex::forget();

        return [$endpoint, $secret];
    }

    /**
     * @param  array<string, mixed>  $data  any of name, url, events, request_types, is_active
     */
    public function update(User $actor, WebhookEndpoint $endpoint, #[SensitiveParameter] array $data): WebhookEndpoint
    {
        $this->authorize($actor);
        $values = $this->validate($data + [
            'name' => $endpoint->name,
            'events' => $endpoint->events,
            'request_types' => $endpoint->request_types,
            'is_active' => $endpoint->is_active,
        ], urlRequired: false);

        DB::transaction(function () use ($actor, $endpoint, $values): void {
            if (isset($values['url']) && $this->readUrl($endpoint) === $values['url']) {
                unset($values['url'], $values['url_host']);
            }

            $endpoint->forceFill($values);
            $changed = array_keys($endpoint->getDirty());
            $endpoint->save();

            if ($changed !== []) {
                $this->record(AuditAction::WebhookUpdated, $actor, $endpoint, ['fields' => array_values(array_diff($changed, ['url_host']))]);
            }
        });

        WebhookEndpointIndex::forget();

        return $endpoint;
    }

    /** WH-05: a new secret; the previous one keeps signing for a day. */
    public function rotateSecret(User $actor, WebhookEndpoint $endpoint): string
    {
        $this->authorize($actor);
        $secret = WebhookSigner::newSecret();

        DB::transaction(function () use ($actor, $endpoint, $secret): void {
            try {
                $previous = $endpoint->credentials()[1][0];
            } catch (DecryptException) {
                $previous = null;
            }

            $endpoint->forceFill([
                'secret' => $secret,
                'previous_secret' => $previous,
                'previous_secret_until' => $previous === null ? null : now()->addHours(self::OVERLAP_HOURS),
            ])->save();
            $this->record(AuditAction::WebhookSecretRotated, $actor, $endpoint);
        });

        return $secret;
    }

    /**
     * WH-04, NF-178: customer contacts are sent only by an explicit, confirmed switch, after the policy names the
     * receivers.
     */
    public function setContacts(User $actor, WebhookEndpoint $endpoint, bool $on): void
    {
        $this->authorize($actor);

        if ($on && ! app(IntegrationSettings::class)->integrations_policy_ack) {
            $this->fail('with_contacts', __('integrations.errors.policy_first'));
        }

        if ($endpoint->with_contacts === $on) {
            return;
        }

        DB::transaction(function () use ($actor, $endpoint, $on): void {
            $endpoint->forceFill(['with_contacts' => $on])->save();
            $this->record($on ? AuditAction::WebhookContactsEnabled : AuditAction::WebhookContactsDisabled, $actor, $endpoint);
        });

        WebhookEndpointIndex::forget();
    }

    /** Deletes the address with its message journal. */
    public function delete(User $actor, WebhookEndpoint $endpoint): void
    {
        $this->authorize($actor);

        DB::transaction(function () use ($actor, $endpoint): void {
            $this->record(AuditAction::WebhookDeleted, $actor, $endpoint);
            $endpoint->delete();
        });

        WebhookEndpointIndex::forget();
    }

    /**
     * WH-11 «Проверить»: a `ping` sent at once, not through the queue. A good answer clears the failure counters and
     * the pause; the body of the answer is never shown. Refused while webhooks are off (WH-01).
     */
    public function test(User $actor, WebhookEndpoint $endpoint): SendResult
    {
        $this->authorize($actor);

        if (! app(IntegrationSettings::class)->webhooks_enabled) {
            $this->fail('url', __('integrations.webhooks.errors.test_off'));
        }

        $uuid = (string) Str::uuid();
        $body = WebhookEnvelope::encode($uuid, WebhookEvent::Ping, ['message' => 'ping']);

        try {
            [$url, $secrets] = $endpoint->credentials();
        } catch (DecryptException) {
            $this->fail('url', __('integrations.webhooks.errors.unreadable'));
        }

        $result = $this->sender->send($url, $secrets, $body, $uuid, WebhookEvent::Ping);

        WebhookDelivery::query()->forceCreate([
            'webhook_endpoint_id' => $endpoint->id,
            'event' => WebhookEvent::Ping,
            'event_uuid' => $uuid,
            'payload' => $body,
            'payload_sha256' => hash('sha256', $body),
            'payload_bytes' => strlen($body),
            'status' => $result->successful() ? WebhookDeliveryStatus::Sent : WebhookDeliveryStatus::Failed,
            'attempts' => 1,
            'last_http_status' => $result->status,
            'last_error' => $result->failure,
            'duration_ms' => $result->durationMs,
            'sent_at' => $result->successful() ? now() : null,
        ]);

        if ($result->successful() && $this->breaker->success($endpoint->id, $result->slow())) {
            $this->deliverer->resume($endpoint->id);
        }

        return $result;
    }

    /** WH-08: a disabled address comes back only after a successful check. */
    public function enable(User $actor, WebhookEndpoint $endpoint): SendResult
    {
        $result = $this->test($actor, $endpoint);

        if ($result->successful()) {
            DB::transaction(function () use ($actor, $endpoint): void {
                WebhookEndpoint::query()->toBase()->where('id', $endpoint->id)->update([
                    'disabled_at' => null, 'disabled_reason' => null, 'is_active' => true, 'updated_at' => now(),
                ]);
                $this->record(AuditAction::WebhookEnabled, $actor, $endpoint);
            });
            WebhookEndpointIndex::forget();
        }

        return $result;
    }

    /**
     * WH-11 «Отправить повторно»: a new message with a new id and the current figures, not the old body.
     */
    public function resend(User $actor, WebhookDelivery $delivery): WebhookDelivery
    {
        $this->authorize($actor);
        $endpoint = WebhookEndpoint::query()->whereKey($delivery->webhook_endpoint_id)->firstOrFail();

        if (! app(IntegrationSettings::class)->webhooks_enabled || ! $endpoint->is_active || $endpoint->disabled_at !== null) {
            $this->fail('delivery', __('integrations.webhooks.errors.resend_off'));
        }

        $data = match ($delivery->event) {
            WebhookEvent::Ping => ['message' => 'ping'],
            WebhookEvent::StockChanged => $this->currentStock($delivery),
            WebhookEvent::OrderCreated, WebhookEvent::OrderUpdated => $this->currentOrder($delivery, $endpoint->with_contacts),
            WebhookEvent::OrderStatusChanged => $this->currentOrder($delivery, $endpoint->with_contacts) + $this->previousStatus($delivery),
            default => $this->storedData($delivery),
        };

        return $this->outbox->add($endpoint->id, $delivery->event, $data, $delivery->subject_type === 'order' ? $delivery->subject_id : null);
    }

    /**
     * @return array<string, mixed>
     */
    private function currentOrder(WebhookDelivery $delivery, bool $contacts): array
    {
        $order = $delivery->subject_id === null ? null : Order::withTrashed()->find($delivery->subject_id);

        if ($order === null) {
            $this->fail('delivery', __('integrations.webhooks.errors.order_gone'));
        }

        return $this->orders->data($order, $contacts);
    }

    /**
     * @return array<string, mixed>
     */
    private function previousStatus(WebhookDelivery $delivery): array
    {
        $decoded = $delivery->payload === null ? null : json_decode($delivery->payload, true);
        $previous = is_array($decoded) ? ($decoded['data']['previous_status'] ?? null) : null;

        return $previous === null ? [] : ['previous_status' => $previous];
    }

    /**
     * @return array<string, mixed>
     */
    private function currentStock(WebhookDelivery $delivery): array
    {
        $skus = array_column($this->storedData($delivery)['items'] ?? [], 'sku');
        $items = [];

        foreach ([Product::query()->where('has_variants', false), ProductVariant::query()] as $query) {
            foreach ($query->whereIn('sku', $skus)->orderBy('id')->get(['id', 'sku', 'stock_qty', 'reserved_qty']) as $unit) {
                $items[] = StockWebhooks::item((string) $unit->sku, $unit->stock_qty, (int) $unit->reserved_qty);
            }
        }

        return ['items' => $items];
    }

    /**
     * @return array<string, mixed>
     */
    private function storedData(WebhookDelivery $delivery): array
    {
        $decoded = $delivery->payload === null ? null : json_decode($delivery->payload, true);

        if (! is_array($decoded) || ! is_array($decoded['data'] ?? null)) {
            $this->fail('delivery', __('integrations.webhooks.errors.body_gone'));
        }

        return $decoded['data'];
    }

    private function readUrl(WebhookEndpoint $endpoint): ?string
    {
        try {
            return $endpoint->credentials()[0];
        } catch (DecryptException) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function validate(#[SensitiveParameter] array $data, bool $urlRequired = true): array
    {
        $name = trim((string) ($data['name'] ?? ''));

        if ($name === '' || mb_strlen($name) > 255) {
            $this->fail('name', __('integrations.webhooks.errors.name'));
        }

        $events = array_values(array_unique(array_map(strval(...), (array) ($data['events'] ?? []))));

        if ($events === [] || array_diff($events, array_map(fn (WebhookEvent $event): string => $event->value, self::SELECTABLE_EVENTS)) !== []) {
            $this->fail('events', __('integrations.webhooks.errors.events'));
        }

        $types = array_values(array_unique(array_map(strval(...), (array) ($data['request_types'] ?? []))));

        if ($types === [] || array_filter($types, fn (string $type): bool => OrderType::tryFrom($type) === null) !== []) {
            $this->fail('request_types', __('integrations.webhooks.errors.types'));
        }

        $values = ['name' => $name, 'events' => $events, 'request_types' => $types, 'is_active' => (bool) ($data['is_active'] ?? true)];
        $url = trim((string) ($data['url'] ?? ''));

        if ($url === '' && ! $urlRequired) {
            return $values;
        }

        // WH-06: checked when it is saved, and again before every request.
        try {
            $target = $this->guard->check($url);
        } catch (OutboundUrlException $e) {
            $this->fail('url', __('integrations.url_problems.'.$e->problem->value));
        }

        return $values + ['url' => $url, 'url_host' => mb_substr($target->host, 0, 255)];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function record(AuditAction $action, User $actor, WebhookEndpoint $endpoint, array $data = []): void
    {
        // Only the host, never the address or a secret.
        $this->audit->record($action, $actor, $endpoint, ['host' => $endpoint->url_host] + $data);
    }

    private function authorize(User $actor): void
    {
        if (! $this->permissions->allows($actor, 'webhooks.manage')) {
            throw new AuthorizationException;
        }
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages(['data.'.$field => $message]);
    }
}
