<?php

declare(strict_types=1);

namespace App\Services\Integrations\Webhooks;

use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookDisableReason;
use App\Enums\WebhookFailure;
use App\Jobs\DeliverWebhook;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Settings\IntegrationSettings;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Encryption\DecryptException;

/**
 * WH-07: one attempt of one message. The schedule of a message is its own (the queue never retries the job), so a
 * message that must wait is queued again without spending an attempt.
 */
final class WebhookDeliverer
{
    /** Delay after the failed attempt number 1…6; the seventh failure ends the message. */
    public const LADDER = [60, 300, 1800, 7200, 21600, 86400];

    /** A claimed message is nobody else's for this long. */
    private const CLAIM_SECONDS = 90;

    private const MAX_RETRY_AFTER = 3600;

    public function __construct(
        private readonly WebhookFeatures $features,
        private readonly WebhookSender $sender,
        private readonly WebhookThrottle $throttle,
        private readonly WebhookBreaker $breaker,
    ) {}

    public function deliver(int $deliveryId): void
    {
        if (! $this->features->enabled()) {
            return;
        }

        $delivery = WebhookDelivery::query()->whereKey($deliveryId)->first();

        if ($delivery === null || $delivery->status !== WebhookDeliveryStatus::Pending) {
            return;
        }

        $endpoint = WebhookEndpoint::query()->whereKey($delivery->webhook_endpoint_id)->first();

        if ($endpoint === null || ! $endpoint->is_active || $endpoint->disabled_at !== null) {
            return;
        }

        if ($this->breaker->isPaused($endpoint)) {
            $this->wait($delivery, $endpoint);

            return;
        }

        if ($delivery->next_attempt_at !== null && $delivery->next_attempt_at->gt(now())) {
            return;
        }

        if (! $this->throttle->allowsSending() || ! $this->throttle->hit($endpoint->id)) {
            $this->postpone($delivery->id, $this->throttle->nextSlot());

            return;
        }

        $probe = false;

        if ($endpoint->pause_step > 0) {
            $probe = $this->breaker->claimProbe($endpoint->id);

            if (! $probe) {
                return;
            }
        }

        if (! $this->claim($delivery->id)) {
            return;
        }

        $this->attempt($delivery->refresh(), $endpoint, $probe);
    }

    private function attempt(WebhookDelivery $delivery, WebhookEndpoint $endpoint, bool $probe): void
    {
        try {
            [$url, $secrets] = $endpoint->credentials();
        } catch (DecryptException) {
            // NF-177: never send unsigned or half-configured messages.
            $this->breaker->disable($endpoint->id, WebhookDisableReason::SecretUnreadable);

            return;
        }

        $body = $this->body($delivery, $endpoint);

        if ($body === null) {
            $this->finish($delivery->id, WebhookDeliveryStatus::Cancelled, []);

            return;
        }

        $startedAt = now();
        $result = $this->sender->send($url, $secrets, $body, $delivery->event_uuid, $delivery->event);
        $this->throttle->spend($startedAt, $result->durationMs);

        $facts = ['last_http_status' => $result->status, 'last_error' => $result->failure?->value, 'duration_ms' => $result->durationMs];

        if ($result->successful()) {
            $this->finish($delivery->id, WebhookDeliveryStatus::Sent, $facts + ['sent_at' => now()]);

            if ($this->breaker->success($endpoint->id, $result->slow())) {
                $this->resume($endpoint->id);
            }

            return;
        }

        $dead = $delivery->attempts > count(self::LADDER);

        if ($result->failure === WebhookFailure::Gone) {
            // The address is switched off and this message is cancelled with the other waiting ones.
            $this->write($delivery->id, $facts);
        } elseif ($dead) {
            $this->finish($delivery->id, WebhookDeliveryStatus::Dead, $facts);
        } else {
            $this->write($delivery->id, $facts);
        }

        $this->breaker->failure($endpoint->id, $result->failure, $result->slow(), $probe, $delivery->id);

        if ($result->failure !== WebhookFailure::Gone && ! $dead) {
            $this->retry($delivery->id, $endpoint->id, $delivery->attempts, $result);
        }
    }

    private function retry(int $deliveryId, int $endpointId, int $attempts, SendResult $result): void
    {
        $seconds = self::LADDER[max($attempts, 1) - 1];

        if ($result->failure === WebhookFailure::RateLimited && $result->retryAfter !== null && $result->retryAfter <= self::MAX_RETRY_AFTER) {
            $seconds = max($result->retryAfter, 1);
        }

        $at = now()->addSeconds($seconds);
        $endpoint = WebhookEndpoint::query()->whereKey($endpointId)->first(['id', 'paused_until', 'disabled_at']);

        if ($endpoint === null || $endpoint->disabled_at !== null) {
            return;
        }

        if ($endpoint->paused_until !== null && $endpoint->paused_until->gt($at)) {
            $at = $endpoint->paused_until;
        }

        $this->postpone($deliveryId, $at);
    }

    /**
     * WH-08: the address is paused. The message waits for the end of the pause; one job per pause is queued for that
     * moment (the probe), the other messages are queued again when the address answers.
     */
    private function wait(WebhookDelivery $delivery, WebhookEndpoint $endpoint): void
    {
        $until = $endpoint->paused_until;

        if ($until === null) {
            return;
        }

        if ($delivery->next_attempt_at === null || $delivery->next_attempt_at->lt($until)) {
            $this->write($delivery->id, ['next_attempt_at' => $until]);
        }

        $this->breaker->queueProbe($endpoint->id, $delivery->id, $until);
    }

    /** Queue again the messages that waited for the address, at most 60 a minute. */
    public function resume(int $endpointId): void
    {
        $ids = WebhookDelivery::query()
            ->where('webhook_endpoint_id', $endpointId)
            ->where('status', WebhookDeliveryStatus::Pending->value)
            ->where('next_attempt_at', '<=', now()->addSeconds(self::CLAIM_SECONDS + WebhookBreaker::PROBE_SECONDS))
            ->orderBy('id')
            ->limit(WebhookOutbox::MAX_PENDING)
            ->pluck('id');

        foreach ($ids->chunk(WebhookThrottle::PER_MINUTE)->values() as $minute => $chunk) {
            $at = now()->addMinutes($minute);

            foreach ($chunk as $id) {
                $this->postpone((int) $id, $at);
            }
        }
    }

    /** Queue a waiting message for a later moment. */
    public function postpone(int $deliveryId, CarbonInterface $at): void
    {
        // MySQL counts changed rows only: a message already set to this moment in this second reports none, and still
        // needs its job.
        if ($this->write($deliveryId, ['next_attempt_at' => $at]) === 1
            || WebhookDelivery::query()->whereKey($deliveryId)->where('status', WebhookDeliveryStatus::Pending->value)->exists()) {
            DeliverWebhook::dispatch($deliveryId)->delay($at);
        }
    }

    private function claim(int $deliveryId): bool
    {
        return WebhookDelivery::query()->toBase()
            ->where('id', $deliveryId)
            ->where('status', WebhookDeliveryStatus::Pending->value)
            ->where(fn ($query) => $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->increment('attempts', 1, ['next_attempt_at' => now()->addSeconds(self::CLAIM_SECONDS), 'updated_at' => now()]) === 1;
    }

    /**
     * The stored body, without the customer block once contacts may no longer leave the shop (NF-178).
     */
    private function body(WebhookDelivery $delivery, WebhookEndpoint $endpoint): ?string
    {
        $body = $delivery->payload;

        if ($body === null || ! WebhookEnvelope::hasContacts($body)) {
            return $body;
        }

        if ($endpoint->with_contacts && app(IntegrationSettings::class)->integrations_policy_ack) {
            return $body;
        }

        $decoded = json_decode($body, true);
        unset($decoded['data']['customer']);
        $body = (string) json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->write($delivery->id, ['payload' => $body, 'payload_sha256' => hash('sha256', $body), 'payload_bytes' => strlen($body)]);

        return $body;
    }

    /**
     * A message that will not be tried again.
     *
     * @param  array<string, mixed>  $values
     */
    private function finish(int $deliveryId, WebhookDeliveryStatus $status, array $values): void
    {
        $this->write($deliveryId, $values + ['status' => $status->value, 'next_attempt_at' => null]);
        WebhookPayloads::eraseContacts($deliveryId);
    }

    /**
     * Only a waiting message changes: one cancelled meanwhile stays cancelled.
     *
     * @param  array<string, mixed>  $values
     */
    private function write(int $deliveryId, array $values): int
    {
        return WebhookDelivery::query()->toBase()
            ->where('id', $deliveryId)
            ->where('status', WebhookDeliveryStatus::Pending->value)
            ->update($values + ['updated_at' => now()]);
    }
}
