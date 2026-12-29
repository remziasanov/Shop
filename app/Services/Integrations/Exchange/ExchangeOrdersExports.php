<?php

declare(strict_types=1);

namespace App\Services\Integrations\Exchange;

use App\Enums\ExchangeOrdersFormat;
use App\Enums\ExchangeOrdersSchedule;
use App\Enums\ExchangeRunState;
use App\Enums\ExportStatus;
use App\Enums\ExportType;
use App\Jobs\ExportExchangeOrders;
use App\Models\ExchangeRun;
use App\Models\Export;
use App\Models\User;
use App\Services\Export\ExportManager;
use App\Services\Users\PermissionService;
use App\Settings\IntegrationSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * IX-08, IX-09: the order export of the shop, by the button and by the schedule. Both share the position
 * `exchange_orders_cursor`; the file is built by a queued job into «Выгрузки», and only a finished file marks the requests
 * and moves the position. The API has its own `since` and moves nothing ({@see ExchangeOrdersApi}).
 */
final class ExchangeOrdersExports
{
    public const BUTTON = 'button';

    public const SCHEDULE = 'schedule';

    /** Requests in one file; the rest goes to the next one. */
    public const MAX_ORDERS = 2000;

    /** A job reads no further chunk after this many seconds. */
    public const BUDGET_SECONDS = 20;

    private const MARK_CHUNK = 500;

    public function __construct(
        private readonly ExchangeFeatures $features,
        private readonly ExchangeOrdersSelection $selection,
        private readonly ExchangeOrdersBuilder $builder,
        private readonly ExchangeOutbox $outbox,
        private readonly ExchangeJournal $journal,
        private readonly ExportManager $manager,
        private readonly PermissionService $permissions,
    ) {}

    /** NF-178: contacts leave the shop with the switch and the policy flag only. */
    public function contacts(): bool
    {
        $settings = app(IntegrationSettings::class);

        return $settings->exchange_orders_contacts && $settings->integrations_policy_ack;
    }

    public function mayExport(User $actor): bool
    {
        return $this->permissions->allowsAll($actor, ['exchange.manage', 'orders.export']);
    }

    /**
     * «Выгрузить сейчас»: null when nothing changed since the last export.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function request(User $actor): ?Export
    {
        if (! $this->mayExport($actor)) {
            throw new AuthorizationException;
        }

        if (! $this->features->ordersEnabled()) {
            $this->refuse('switched_off');
        }

        if ($this->pending()) {
            $this->refuse('busy');
        }

        if (! $this->hasChanges()) {
            $this->journal->outbound(ExchangeRunState::Unchanged, now(), 'integrations.exchange.orders.run.button');

            return null;
        }

        return $this->queue(self::BUTTON, $actor->id);
    }

    /**
     * The schedule step of `shop:integrations`.
     */
    public function queueDue(): bool
    {
        $schedule = app(IntegrationSettings::class)->exchange_orders_schedule;

        if (! $this->features->ordersEnabled() || $schedule === ExchangeOrdersSchedule::Off || ! $this->isDue($schedule) || $this->pending()) {
            return false;
        }

        if (! $this->hasChanges()) {
            $this->journal->outbound(ExchangeRunState::Unchanged, now(), 'integrations.exchange.orders.run.schedule');

            return false;
        }

        $this->queue(self::SCHEDULE, null);

        return true;
    }

    /**
     * The job: one file. A follow-up file is queued while requests are left.
     */
    public function build(int $exportId, int $waits = 0): void
    {
        $export = Export::query()->find($exportId);

        if ($export === null || in_array($export->status, [ExportStatus::Completed, ExportStatus::Failed], true)) {
            return;
        }

        $lock = Cache::lock('exchange-orders-export', 60);

        if (! $lock->get()) {
            if ($waits < 20) {
                ExportExchangeOrders::dispatch($exportId, $waits + 1)->delay(30);
            } else {
                $this->fail($export);
            }

            return;
        }

        try {
            $this->write($export);
        } finally {
            $lock->release();
        }
    }

    public function fail(Export $export, ?Throwable $error = null): void
    {
        $this->manager->markFailed($export, $error?->getMessage() ?? __('integrations.exchange.orders.errors.failed'));
        $this->journal->outbound(ExchangeRunState::Failed, $export->created_at ?? now(), 'integrations.exchange.orders.run.'.$this->trigger($export).'_failed', $export);
    }

    /**
     * IX-08: the requests of a built file are marked as known to the accounting program. A technical mark, not a change
     * of the request: `updated_at` stays, or every export would bring the same requests back.
     *
     * @param  list<int>  $ids
     */
    public function mark(array $ids): void
    {
        foreach (array_chunk($ids, self::MARK_CHUNK) as $chunk) {
            DB::table('orders')->whereIn('id', $chunk)->update(['exchange_exported_at' => now()]);
        }
    }

    public function format(): ExchangeOrdersFormat
    {
        return app(IntegrationSettings::class)->exchange_orders_format;
    }

    public function pending(): bool
    {
        return Export::query()
            ->whereIn('status', [ExportStatus::Queued->value, ExportStatus::Processing->value])
            // A job that died without a trace does not stop the export for good.
            ->where('created_at', '>', now()->subHour())
            ->where('params->exchange', true)
            ->exists();
    }

    private function hasChanges(): bool
    {
        return $this->selection->query(app(IntegrationSettings::class)->exchange_orders_cursor, $this->selection->until())->exists();
    }

    private function isDue(ExchangeOrdersSchedule $schedule): bool
    {
        $last = ExchangeRun::query()
            ->whereNull('exchange_source_id')
            ->whereIn('message_key', ['integrations.exchange.orders.run.schedule', 'integrations.exchange.orders.run.schedule_failed'])
            ->orderByDesc('id')
            ->first();

        if ($last === null) {
            return true;
        }

        // The command runs every ten minutes: half a step early is on time.
        return $schedule === ExchangeOrdersSchedule::Hourly
            ? $last->started_at->lessThanOrEqualTo(now()->subMinutes(55))
            : $last->started_at->lessThan(now()->startOfDay());
    }

    private function queue(string $trigger, ?int $userId, int $part = 1): Export
    {
        $export = Export::query()->create([
            'user_id' => $userId,
            'type' => $this->format() === ExchangeOrdersFormat::CommerceMl ? ExportType::OrdersCommerceMl : ExportType::Orders,
            'status' => ExportStatus::Queued,
            'params' => ['exchange' => true, 'trigger' => $trigger, 'part' => $part],
            'rows' => 0,
        ]);

        ExportExchangeOrders::dispatch($export->id);

        return $export;
    }

    private function write(Export $export): void
    {
        $startedAt = now();
        $trigger = $this->trigger($export);
        $format = $export->type === ExportType::OrdersCommerceMl ? ExchangeOrdersFormat::CommerceMl : ExchangeOrdersFormat::Xlsx;
        $disk = Storage::disk(ExportManager::DISK);
        $relative = 'exports/'.$export->id.'/orders-exchange-'.$startedAt->format('Ymd-His').'.'.$export->type->extension();

        try {
            if (! $this->features->ordersEnabled()) {
                throw new \RuntimeException(__('integrations.exchange.orders.errors.switched_off'));
            }

            $export->update(['status' => ExportStatus::Processing, 'failure_message' => null]);
            $disk->makeDirectory(dirname($relative));

            $file = $this->builder->build(
                $format,
                $disk->path($relative),
                app(IntegrationSettings::class)->exchange_orders_cursor,
                $this->selection->until(),
                $this->contacts(),
                self::MAX_ORDERS,
                microtime(true) + self::BUDGET_SECONDS,
            );

            if ($trigger === self::SCHEDULE && $file->ids !== []) {
                $this->outbox->put($disk->path($relative), $export->type->extension(), $startedAt);
                $this->outbox->prune();
            }

            $bytes = $disk->size($relative);

            // The file is there: only now the requests count as exported.
            DB::transaction(function () use ($file): void {
                $this->mark($file->ids);
                $this->moveCursor($file->last);
            });
        } catch (Throwable $e) {
            report($e);
            $disk->delete($relative);
            $this->fail($export, $e);

            return;
        }

        $this->manager->complete($export, $relative, $file->rows);
        $this->journal->outbound(ExchangeRunState::Done, $startedAt, 'integrations.exchange.orders.run.'.$trigger, $export, $bytes, count($file->ids));

        $part = (int) ($export->params['part'] ?? 1);

        // A scheduled chain never writes more files than the folder keeps: the rest waits for the next round.
        if ($file->more && ($trigger !== self::SCHEDULE || $part < app(IntegrationSettings::class)->exchange_orders_keep)) {
            $this->queue($trigger, $export->user_id, $part + 1);
        }
    }

    /**
     * @param  array{0: string, 1: int}|null  $last
     */
    private function moveCursor(?array $last): void
    {
        if ($last === null) {
            return;
        }

        $settings = app(IntegrationSettings::class);
        // Fresh values: saving writes every setting of the group.
        $settings->refresh();
        $settings->exchange_orders_cursor = $last;
        $settings->save();
    }

    private function trigger(Export $export): string
    {
        return ($export->params['trigger'] ?? null) === self::SCHEDULE ? self::SCHEDULE : self::BUTTON;
    }

    private function refuse(string $reason): never
    {
        throw ValidationException::withMessages(['export' => __('integrations.exchange.orders.errors.'.$reason)]);
    }
}
