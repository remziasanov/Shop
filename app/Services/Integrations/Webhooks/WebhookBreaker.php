<?php

declare(strict_types=1);

namespace App\Services\Integrations\Webhooks;

use App\Enums\AuditAction;
use App\Enums\StatusChangeSource;
use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookDisableReason;
use App\Enums\WebhookFailure;
use App\Jobs\DeliverWebhook;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\Users\AuditLogger;
use App\Settings\IntegrationSettings;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * WH-08: the pause after a series of failures or slow answers, and the switching off of an address that stays broken.
 * Counters are changed under the lock of the address row.
 */
final class WebhookBreaker
{
    public const FAILURES_TO_PAUSE = 3;

    public const SLOW_TO_PAUSE = 10;

    public const SLOW_MS = 5000;

    public const FAILURES_TO_DISABLE = 10;

    /** Pause lengths in seconds by step: 1, 5 and 30 minutes, 2 and 6 hours. */
    public const PAUSES = [60, 300, 1800, 7200, 21600];

    /** How long the single probe after a pause keeps the others waiting. */
    public const PROBE_SECONDS = 60;

    public function __construct(private readonly AuditLogger $audit, private readonly WebhookNotifier $notifier) {}

    public function isPaused(WebhookEndpoint $endpoint): bool
    {
        return $endpoint->paused_until !== null && $endpoint->paused_until->gt(now());
    }

    /**
     * The pause is over but not yet confirmed: exactly one caller gets true and sends the probe.
     */
    public function claimProbe(int $endpointId): bool
    {
        return WebhookEndpoint::query()->toBase()->where('id', $endpointId)
            ->where('pause_step', '>', 0)
            ->where('paused_until', '<=', now())
            ->update(['paused_until' => now()->addSeconds(self::PROBE_SECONDS)]) === 1;
    }

    /**
     * @param  bool  $slow  a slow answer or a slow address check (WH-09)
     * @return bool whether the address was recovering from a pause (its waiting messages can go again)
     */
    public function success(int $endpointId, bool $slow): bool
    {
        return DB::transaction(function () use ($endpointId, $slow): bool {
            $endpoint = $this->lock($endpointId);

            if ($endpoint === null) {
                return false;
            }

            $recovering = $endpoint->pause_step > 0;
            $values = [
                'failures_in_row' => 0, 'failures_since_success' => 0, 'failing_since' => null,
                'pause_step' => 0, 'paused_until' => null, 'last_success_at' => now(),
                'slow_in_row' => $slow ? $endpoint->slow_in_row + 1 : 0,
            ];

            if ($values['slow_in_row'] >= self::SLOW_TO_PAUSE) {
                $values = array_merge($values, $this->pauseValues($endpoint->pause_step), ['slow_in_row' => 0]);
                $this->write($endpointId, $values);
                $this->postpone($endpointId, $values['paused_until']);

                return false;
            }

            $this->write($endpointId, $values);

            return $recovering;
        });
    }

    /**
     * @param  bool  $slow  a slow answer or a slow address check (WH-09)
     * @param  bool  $probe  the attempt was the probe after a pause: any failure starts the next step
     * @param  int|null  $deliveryId  the message of this attempt, which gets its own retry from the caller
     */
    public function failure(int $endpointId, WebhookFailure $failure, bool $slow, bool $probe, ?int $deliveryId = null): void
    {
        DB::transaction(function () use ($endpointId, $failure, $slow, $probe, $deliveryId): void {
            $endpoint = $this->lock($endpointId);

            if ($endpoint === null || $endpoint->disabled_at !== null) {
                return;
            }

            if ($failure === WebhookFailure::Gone) {
                $this->disable($endpointId, WebhookDisableReason::Gone, $failure);

                return;
            }

            $values = [
                'failures_in_row' => $endpoint->failures_in_row + 1,
                'failures_since_success' => $endpoint->failures_since_success + 1,
                'failing_since' => $endpoint->failing_since ?? now(),
                'last_failure_at' => now(),
                'slow_in_row' => $slow ? $endpoint->slow_in_row + 1 : 0,
            ];

            if ($this->shouldDisable($values['failing_since'], $values['failures_since_success'])) {
                $this->write($endpointId, $values);
                $this->disable($endpointId, WebhookDisableReason::Failures, $failure);

                return;
            }

            $series = $endpoint->pause_step === 0
                && ($values['failures_in_row'] >= self::FAILURES_TO_PAUSE || $values['slow_in_row'] >= self::SLOW_TO_PAUSE);

            if ($probe || $series) {
                $values = array_merge($values, $this->pauseValues($endpoint->pause_step), ['failures_in_row' => 0, 'slow_in_row' => 0]);
                $this->write($endpointId, $values);
                $this->postpone($endpointId, $values['paused_until']);
                $this->scheduleProbe($endpointId, $values['paused_until'], $deliveryId);

                return;
            }

            $this->write($endpointId, $values);
        });
    }

    public function shouldDisable(?CarbonInterface $failingSince, int $failures): bool
    {
        $hours = app(IntegrationSettings::class)->webhook_disable_after_hours;

        return $failingSince !== null && $failures >= self::FAILURES_TO_DISABLE && $failingSince->lte(now()->subHours($hours));
    }

    /**
     * Switches the address off: its waiting messages are cancelled and the owner is told once.
     */
    public function disable(int $endpointId, WebhookDisableReason $reason, ?WebhookFailure $failure = null): void
    {
        $switched = WebhookEndpoint::query()->toBase()->where('id', $endpointId)->whereNull('disabled_at')
            ->update(['disabled_at' => now(), 'disabled_reason' => $reason->value, 'paused_until' => null, 'updated_at' => now()]);

        if ($switched === 0) {
            return;
        }

        WebhookEndpointIndex::forget();
        WebhookPayloads::cancelPending($endpointId);

        $endpoint = WebhookEndpoint::query()->whereKey($endpointId)->first(['id', 'name', 'url_host']);

        if ($endpoint === null) {
            return;
        }

        $this->audit->record(AuditAction::WebhookDisabled, null, $endpoint, ['host' => $endpoint->url_host, 'reason' => $reason->value], StatusChangeSource::System);
        DB::afterCommit(fn () => $this->notifier->disabled($endpoint->name, $endpoint->url_host, $reason, $failure));
    }

    /** WH-08: the waiting messages wait for the end of the pause; no attempt is spent. */
    private function postpone(int $endpointId, CarbonInterface $until): void
    {
        WebhookDelivery::query()->toBase()
            ->where('webhook_endpoint_id', $endpointId)
            ->where('status', WebhookDeliveryStatus::Pending->value)
            ->where('next_attempt_at', '<', $until)
            ->update(['next_attempt_at' => $until]);
    }

    /**
     * Queues the one job of the end of a pause. Claims the key of the pause: true for one caller only.
     */
    public function queueProbe(int $endpointId, int $deliveryId, CarbonInterface $until): void
    {
        if (Cache::add('webhooks:probe:'.$endpointId.':'.$until->getTimestamp(), true, $until->copy()->addMinutes(10))) {
            DeliverWebhook::dispatch($deliveryId)->delay($until);
        }
    }

    /**
     * The failed message may wait longer than the pause (its own ladder), so another waiting one is queued for the end
     * of the pause; without it nothing would probe the address before the sweep.
     */
    private function scheduleProbe(int $endpointId, CarbonInterface $until, ?int $exceptId): void
    {
        $id = WebhookDelivery::query()
            ->where('webhook_endpoint_id', $endpointId)
            ->where('status', WebhookDeliveryStatus::Pending->value)
            ->where('next_attempt_at', '<=', $until)
            ->when($exceptId !== null, fn ($query) => $query->where('id', '!=', $exceptId))
            ->orderBy('id')
            ->value('id');

        if ($id !== null) {
            DB::afterCommit(fn () => $this->queueProbe($endpointId, (int) $id, $until));
        }
    }

    /**
     * @return array{pause_step: int, paused_until: CarbonInterface}
     */
    private function pauseValues(int $currentStep): array
    {
        $step = min($currentStep + 1, count(self::PAUSES));

        return ['pause_step' => $step, 'paused_until' => now()->addSeconds(self::PAUSES[$step - 1])];
    }

    private function lock(int $endpointId): ?WebhookEndpoint
    {
        return WebhookEndpoint::query()->whereKey($endpointId)->lockForUpdate()
            ->first(['id', 'failures_in_row', 'slow_in_row', 'failures_since_success', 'failing_since', 'pause_step', 'disabled_at']);
    }

    /**
     * Written past the model: the encrypted address and secret are not touched.
     *
     * @param  array<string, mixed>  $values
     */
    private function write(int $endpointId, array $values): void
    {
        WebhookEndpoint::query()->toBase()->where('id', $endpointId)->update($values + ['updated_at' => now()]);
    }
}
