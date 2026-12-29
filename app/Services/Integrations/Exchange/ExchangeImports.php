<?php

declare(strict_types=1);

namespace App\Services\Integrations\Exchange;

use App\Enums\ExchangeRunState;
use App\Enums\ImportStatus;
use App\Exceptions\ImportBusyException;
use App\Jobs\CheckExchangeImport;
use App\Models\ExchangeSource;
use App\Models\Import;
use App\Models\User;
use App\Services\Import\ImportRunner;
use App\Services\Users\PermissionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * IX-06: the life of an automatic import around the existing pipeline: one import at a time, the safeguards after the
 * analysis, «Ждёт решения» and the two answers to it.
 */
final class ExchangeImports
{
    /** States in which an automatic import holds the only import slot. */
    private const BUSY = [ImportStatus::Analyzing, ImportStatus::Analyzed, ImportStatus::Queued, ImportStatus::Processing];

    public function __construct(
        private readonly ExchangeFeatures $features,
        private readonly ExchangeJournal $journal,
        private readonly ExchangeNotifier $notifier,
    ) {}

    /**
     * Run a check-and-write of the import slot alone: a manual start and an automatic import never pass at once.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public function exclusively(callable $work): mixed
    {
        return Cache::lock('import:slot', 30)->block(5, $work);
    }

    /**
     * The automatic import that is working right now, or null.
     */
    public function running(?int $exceptImportId = null): ?Import
    {
        $since = now()->subMinutes(Import::STUCK_AFTER_MINUTES);

        return Import::query()
            ->whereNotNull('exchange_source_id')
            ->whereNull('user_id')
            ->whereIn('status', array_map(fn (ImportStatus $status): string => $status->value, self::BUSY))
            ->where(fn ($query) => $query
                ->where('last_activity_at', '>=', $since)
                ->orWhere(fn ($inner) => $inner->whereNull('last_activity_at')->where('updated_at', '>=', $since)))
            ->when($exceptImportId !== null, fn ($query) => $query->whereKeyNot($exceptImportId))
            ->orderBy('id')
            ->first();
    }

    /**
     * The source waits for a decision or for its own import.
     */
    public function sourceIsBusy(ExchangeSource $source): bool
    {
        return Import::query()
            ->where('exchange_source_id', $source->id)
            ->whereNull('user_id')
            ->where(fn ($query) => $query
                ->where('status', ImportStatus::AwaitingDecision->value)
                ->orWhere(fn ($inner) => $inner
                    ->whereIn('status', array_map(fn (ImportStatus $status): string => $status->value, self::BUSY))
                    ->where('updated_at', '>=', now()->subMinutes(Import::STUCK_AFTER_MINUTES))))
            ->exists();
    }

    public static function isAutomatic(Import $import): bool
    {
        return $import->exchange_source_id !== null && $import->user_id === null;
    }

    /**
     * The analysis job ended: check the result, or record the failure.
     */
    public function analysisFinished(Import $import): void
    {
        if (! self::isAutomatic($import)) {
            return;
        }

        if ($import->status === ImportStatus::Failed) {
            $this->journal->update($import, ExchangeRunState::Failed, 'integrations.exchange.errors.analysis_failed');
        } elseif ($import->status === ImportStatus::Analyzed) {
            CheckExchangeImport::dispatch($import->id);
        }
    }

    /**
     * The safeguards, before the first write; then the import starts or waits for a decision.
     */
    public function decide(Import $import, ExchangeSafeguards $safeguards, ImportRunner $runner): void
    {
        if (! self::isAutomatic($import) || $import->status !== ImportStatus::Analyzed) {
            return;
        }

        if (! $this->features->importEnabled()) {
            $this->close($import, ExchangeRunState::Halted, 'integrations.exchange.halt.switched_off');

            return;
        }

        $found = $safeguards->evaluate($import);

        if ($found !== null) {
            $this->halt($import, $found['code'], $found['params']);

            return;
        }

        $runner->start($import);
    }

    /**
     * «Ждёт решения»: nothing is written, one notice goes to the shop.
     *
     * @param  array<string, int|string>  $params
     */
    public function halt(Import $import, string $code, array $params = []): void
    {
        $message = __('integrations.exchange.halt.'.$code, $params);
        $analysis = $import->analysis ?? [];
        $analysis['exchange']['halt'] = $code;

        $changed = DB::table('imports')
            ->where('id', $import->id)
            ->whereIn('status', [ImportStatus::Analyzing->value, ImportStatus::Analyzed->value])
            ->update([
                'status' => ImportStatus::AwaitingDecision->value,
                'failure_message' => $message,
                'analysis' => json_encode($analysis, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'last_activity_at' => now(),
                'updated_at' => now(),
            ]);

        if ($changed === 0) {
            return;
        }

        $import->refresh();
        $this->journal->update($import, ExchangeRunState::Halted, 'integrations.exchange.halt.'.$code);
        $this->notifier->notify(ExchangeNotifier::HALTED, (string) $import->exchangeSource?->name, $message);
    }

    /**
     * Whether «Запустить всё равно» can apply the file (without the article column there is nothing to apply).
     */
    public function canRunAnyway(Import $import): bool
    {
        return $import->status === ImportStatus::AwaitingDecision && $import->staging_path !== null && $import->files_purged_at === null;
    }

    /**
     * «Запустить всё равно».
     *
     * @throws AuthorizationException
     * @throws ImportBusyException
     */
    public function runAnyway(User $actor, Import $import, ImportRunner $runner): void
    {
        $this->authorize($actor);

        if (! $this->features->importEnabled()) {
            throw new ImportBusyException(__('integrations.exchange.errors.switched_off'));
        }

        $this->exclusively(function () use ($import, $runner): void {
            $import->refresh();

            if (! $this->canRunAnyway($import)) {
                return;
            }

            if (Import::anyRunning() || $this->running($import->id) !== null) {
                throw new ImportBusyException(__('integrations.exchange.errors.busy'));
            }

            DB::table('imports')->where('id', $import->id)->where('status', ImportStatus::AwaitingDecision->value)
                ->update(['status' => ImportStatus::Analyzed->value, 'last_activity_at' => now(), 'updated_at' => now()]);
            $import->refresh();
            $this->journal->update($import, ExchangeRunState::Fetched);
            $runner->start($import);
        });
    }

    /**
     * «Отклонить»: the file is not applied, the source goes on with its next run.
     *
     * @throws AuthorizationException
     */
    public function reject(User $actor, Import $import): void
    {
        $this->authorize($actor);

        if ($import->status === ImportStatus::AwaitingDecision) {
            $this->close($import, ExchangeRunState::Halted, 'integrations.exchange.halt.rejected');
        }
    }

    private function close(Import $import, ExchangeRunState $state, string $messageKey): void
    {
        DB::table('imports')->where('id', $import->id)
            ->whereIn('status', [ImportStatus::AwaitingDecision->value, ImportStatus::Analyzed->value])
            ->update(['status' => ImportStatus::Cancelled->value, 'failure_message' => __($messageKey), 'finished_at' => now(), 'updated_at' => now()]);
        $import->refresh();
        $this->journal->update($import, $state, $messageKey);
    }

    private function authorize(User $actor): void
    {
        if (! app(PermissionService::class)->allows($actor, 'imports.run')) {
            throw new AuthorizationException;
        }
    }
}
