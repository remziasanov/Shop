<?php

declare(strict_types=1);

namespace App\Services\Integrations\Webhooks;

use App\Enums\WebhookDeliveryStatus;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Settings\IntegrationSettings;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * WH-13: the figures of `shop:doctor` about the webhooks.
 */
final class WebhookHealth
{
    /** Messages overdue by more than this mean that the queue is not processed. */
    private const STALE_HOURS = 2;

    public function __construct(private readonly WebhookBreaker $breaker) {}

    /**
     * @return array{endpoints: int, paused: int, disabled: int, stale: int, unreadable: int, contacts_no_policy: int, overflow: int}
     */
    public function get(): array
    {
        $result = ['endpoints' => 0, 'paused' => 0, 'disabled' => 0, 'stale' => 0, 'unreadable' => 0, 'contacts_no_policy' => 0, 'overflow' => 0];
        $settings = app(IntegrationSettings::class);
        $policy = $settings->integrations_policy_ack;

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

        // Overdue, not old: a message waiting for its retry or for the end of a pause is healthy. A switched off
        // function or address sends nothing on purpose. The sweep moves the due time of a message whose job was lost,
        // so with the scheduler running and `queue:work` stopped nothing becomes overdue: a message never tried for
        // 2 hours at an address outside a pause shows that case.
        $since = now()->subHours(self::STALE_HOURS);
        $result['stale'] = $settings->webhooks_enabled ? WebhookDelivery::query()
            ->where('status', WebhookDeliveryStatus::Pending->value)
            ->whereIn('webhook_endpoint_id', WebhookEndpoint::query()->select('id')->where('is_active', true)->whereNull('disabled_at'))
            ->where(fn (Builder $query) => $query->where('next_attempt_at', '<', $since)
                ->orWhere(fn (Builder $never) => $never->where('attempts', 0)->where('created_at', '<', $since)
                    ->whereIn('webhook_endpoint_id', WebhookEndpoint::query()->select('id')->where('pause_step', 0))))
            ->count() : 0;

        return $result;
    }
}
