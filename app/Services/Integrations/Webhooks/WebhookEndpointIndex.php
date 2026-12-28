<?php

declare(strict_types=1);

namespace App\Services\Integrations\Webhooks;

use App\Enums\OrderType;
use App\Enums\WebhookEvent;
use App\Models\WebhookEndpoint;
use Illuminate\Support\Facades\Cache;

/**
 * The addresses that take messages, cached so that an order event costs at most one read (NF-176). Only the choices of
 * an address are cached, never its URL or secret. Forgotten on every change of an address.
 */
final class WebhookEndpointIndex
{
    public const KEY = 'webhooks.active';

    private const TTL_SECONDS = 3600;

    public static function forget(): void
    {
        Cache::forget(self::KEY);
    }

    /**
     * Addresses that are switched on and not disabled.
     *
     * @return list<array{id: int, events: list<string>, request_types: list<string>, with_contacts: bool}>
     */
    public function all(): array
    {
        return Cache::remember(self::KEY, self::TTL_SECONDS, static fn (): array => array_values(WebhookEndpoint::query()
            ->where('is_active', true)
            ->whereNull('disabled_at')
            ->orderBy('id')
            ->get(['id', 'events', 'request_types', 'with_contacts'])
            ->map(static fn (WebhookEndpoint $endpoint): array => [
                'id' => $endpoint->id,
                'events' => $endpoint->events,
                'request_types' => $endpoint->request_types,
                'with_contacts' => $endpoint->with_contacts,
            ])->all()));
    }

    /**
     * @return list<array{id: int, events: list<string>, request_types: list<string>, with_contacts: bool}>
     */
    public function subscribers(WebhookEvent $event, ?OrderType $type = null): array
    {
        return array_values(array_filter($this->all(), static fn (array $endpoint): bool => in_array($event->value, $endpoint['events'], true)
            && ($type === null || in_array($type->value, $endpoint['request_types'], true))));
    }
}
