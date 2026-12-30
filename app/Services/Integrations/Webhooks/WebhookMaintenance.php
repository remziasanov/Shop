<?php

declare(strict_types=1);

namespace App\Services\Integrations\Webhooks;

use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookDisableReason;
use App\Jobs\CollectStockWebhooks;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Models\WebhookStockMark;
use App\Settings\IntegrationSettings;
use Illuminate\Support\Facades\DB;

/**
 * The background care of webhooks: the sweep of `shop:integrations` (NF-175), the journal of `shop:cleanup` (WH-12)
 * and the erasure of messages of an anonymized customer.
 */
final class WebhookMaintenance
{
    /** A message is taken to have lost its job when it is this late. */
    private const LOST_AFTER_SECONDS = 120;

    private const SWEEP_LIMIT = 500;

    private const PURGE_CHUNK = 1000;

    public function __construct(
        private readonly WebhookFeatures $features,
        private readonly WebhookBreaker $breaker,
        private readonly WebhookDeliverer $deliverer,
    ) {}

    /**
     * Switches off addresses that stayed broken, drops old secrets and queues again what lost its job.
     *
     * @return array{disabled: int, queued: int}
     */
    public function sweep(float $deadline): array
    {
        $result = ['disabled' => 0, 'queued' => 0];

        if (! $this->features->enabled()) {
            return $result;
        }

        WebhookEndpoint::query()->toBase()->whereNotNull('previous_secret_until')->where('previous_secret_until', '<=', now())
            ->update(['previous_secret' => null, 'previous_secret_until' => null]);

        $endpoints = WebhookEndpoint::query()->whereNull('disabled_at')->orderBy('id')
            ->get(['id', 'is_active', 'failing_since', 'failures_since_success', 'pause_step', 'paused_until']);

        $stalled = null;

        foreach ($endpoints as $endpoint) {
            if (microtime(true) >= $deadline) {
                return $result;
            }

            if ($this->breaker->shouldDisable($endpoint->failing_since, $endpoint->failures_since_success)) {
                $this->breaker->disable($endpoint->id, WebhookDisableReason::Failures);
                $result['disabled']++;

                continue;
            }

            if (! $endpoint->is_active || $this->breaker->isPaused($endpoint)) {
                continue;
            }

            // After a pause only one probe goes; the rest follow once it succeeds.
            $limit = $endpoint->pause_step > 0 ? 1 : self::SWEEP_LIMIT - $result['queued'];
            $ids = WebhookDelivery::query()
                ->where('webhook_endpoint_id', $endpoint->id)
                ->where('status', WebhookDeliveryStatus::Pending->value)
                ->where('next_attempt_at', '<=', now()->subSeconds(self::LOST_AFTER_SECONDS))
                ->orderBy('id')
                ->limit(max($limit, 0))
                ->pluck('id');

            // While earlier webhook jobs still wait for the worker, another job would only grow the table: the message
            // keeps its job. Asked once, and only when there is something to queue.
            if ($ids->isNotEmpty() && ($stalled ??= $this->queueStalled())) {
                continue;
            }

            foreach ($ids as $position => $id) {
                if (microtime(true) >= $deadline) {
                    return $result;
                }

                // Not due again for a while, so a busy queue or a stopped cron does not get a second job for the same
                // message from the next sweeps right away.
                $this->deliverer->postpone((int) $id, now()->addSeconds(self::LOST_AFTER_SECONDS)->addMinutes(intdiv($position, WebhookThrottle::PER_MINUTE)));
                $result['queued']++;
            }
        }

        if (WebhookStockMark::query()->exists()) {
            CollectStockWebhooks::dispatch();
        }

        return $result;
    }

    /**
     * Whether a webhook job has been waiting for the worker longer than it takes a working queue. Only the database
     * queue can be asked; with another driver the table stays empty.
     */
    private function queueStalled(): bool
    {
        return DB::connection(config('queue.connections.database.connection'))
            ->table((string) config('queue.connections.database.table', 'jobs'))
            ->whereNull('reserved_at')
            ->where('available_at', '<=', now()->getTimestamp() - self::LOST_AFTER_SECONDS)
            ->where('payload', 'like', '%DeliverWebhook%')
            ->exists();
    }

    /**
     * WH-12, NF-175: journal rows past their term, in chunks. No query while webhooks were never on.
     */
    public function purge(float $deadline): int
    {
        if (! $this->features->seen()) {
            return 0;
        }

        $before = now()->subDays(app(IntegrationSettings::class)->webhook_journal_days);
        $purged = 0;

        do {
            $ids = WebhookDelivery::query()->where('created_at', '<', $before)->orderBy('id')->limit(self::PURGE_CHUNK)->pluck('id');
            $deleted = $ids->isEmpty() ? 0 : WebhookDelivery::query()->whereKey($ids->all())->delete();
            $purged += $deleted;
        } while ($deleted === self::PURGE_CHUNK && microtime(true) < $deadline);

        return $purged;
    }

    /**
     * WH-12: the not yet sent messages about the orders of a customer are cancelled and their bodies erased.
     */
    public function forgetCustomer(int $customerId): void
    {
        if (! $this->features->seen()) {
            return;
        }

        $orderIds = DB::table('orders')->select('id')->where('customer_id', $customerId);

        WebhookDelivery::query()
            ->where('status', WebhookDeliveryStatus::Pending->value)
            ->where('subject_type', 'order')
            ->whereIn('subject_id', $orderIds)
            ->update(['status' => WebhookDeliveryStatus::Cancelled->value, 'payload' => null, 'next_attempt_at' => null]);
    }
}
