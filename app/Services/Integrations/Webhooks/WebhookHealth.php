<?php

declare(strict_types=1);

namespace App\Services\Integrations\Webhooks;

use App\Enums\WebhookDeliveryStatus;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Settings\IntegrationSettings;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;

/**
 * WH-13: the figures of `shop:doctor` about the webhooks.
 */
final class WebhookHealth
{
    /** Messages waiting longer than this mean that the queue is not processed. */
    private const STALE_HOURS = 2;

    public function __construct(private readonly WebhookBreaker $breaker) {}

    /**
     * @return array{endpoints: int, paused: int, disabled: int, stale: int, unreadable: int, contacts_no_policy: int, overflow: int}
     */
    public function get(): array
    {
        $result = ['endpoints' => 0, 'paused' => 0, 'disabled' => 0, 'stale' => 0, 'unreadable' => 0, 'contacts_no_policy' => 0, 'overflow' => 0];
        $policy = app(IntegrationSettings::class)->integrations_policy_ack;

        foreach (WebhookEndpoint::query()->orderBy('id')->get() as $endpoint) {
            $result['endpoints']++;
            $result['disabled'] += $endpoint->disabled_at === null ? 0 : 1;
            $result['paused'] += $this->breaker->isPaused($endpoint) ? 1 : 0;
            $result['contacts_no_policy'] += $endpoint->with_contacts && ! $policy ? 1 : 0;
            $result['overflow'] += Cache::has(WebhookOutbox::overflowKey($endpoint->id)) ? 1 : 0;

            try {
                $endpoint->credentials();
            } catch (DecryptException) {
                $result['unreadable']++;
            }
        }

        $result['stale'] = WebhookDelivery::query()
            ->where('status', WebhookDeliveryStatus::Pending->value)
            ->where('created_at', '<', now()->subHours(self::STALE_HOURS))
            ->count();

        return $result;
    }
}
