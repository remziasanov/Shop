<?php

declare(strict_types=1);

namespace App\Services\Integrations\Exchange;

use App\Enums\ExchangeRunState;
use App\Enums\ExchangeSchedule;
use App\Jobs\FetchExchangeFile;
use App\Models\ExchangeRun;
use App\Models\ExchangeSource;
use App\Settings\IntegrationSettings;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * NF-175: the exchange step of `shop:integrations` (the sources that are due) and of `shop:cleanup` (the journal, the
 * processed files and the files of the order export).
 */
final class ExchangeMaintenance
{
    /** The command runs every ten minutes: a source that is due within half a step is taken now. */
    private const TOLERANCE_MINUTES = 5;

    private const PURGE_CHUNK = 1000;

    /** IX-10: «без изменений» rows are kept a week. */
    private const UNCHANGED_DAYS = 7;

    public function __construct(
        private readonly ExchangeFeatures $features,
        private readonly ExchangeFolder $folder,
        private readonly ExchangePaths $paths,
        private readonly ExchangeOutbox $outbox,
    ) {}

    /**
     * Queue a look at every source that is due. No query while the automatic import is off.
     */
    public function queueDue(): int
    {
        if (! $this->features->importEnabled()) {
            return 0;
        }

        $queued = 0;
        $sources = ExchangeSource::query()->where('is_active', true)->whereNull('paused_at')->whereNotNull('mapping')->orderBy('id')->get();

        foreach ($sources as $source) {
            if ($this->isDue($source, now())) {
                FetchExchangeFile::dispatch($source->id);
                $queued++;
            }
        }

        return $queued;
    }

    public function isDue(ExchangeSource $source, CarbonInterface $now): bool
    {
        // A file that was still being written is looked at again at the next round.
        if (isset($source->options['pending_file']) || $source->last_checked_at === null) {
            return true;
        }

        if ($source->schedule === ExchangeSchedule::Daily) {
            $today = $now->copy()->startOfDay()->addHours($source->daily_at ?? 0);

            return $now->greaterThanOrEqualTo($today) && $source->last_checked_at->lessThan($today);
        }

        $minutes = match ($source->schedule) {
            ExchangeSchedule::Every30Minutes => 30,
            ExchangeSchedule::Hourly => 60,
            ExchangeSchedule::Every3Hours => 180,
            ExchangeSchedule::Every6Hours => 360,
        };

        return $source->last_checked_at->lessThanOrEqualTo($now->copy()->subMinutes($minutes - self::TOLERANCE_MINUTES));
    }

    /**
     * IX-10: journal rows past their term, processed files over the limit, abandoned temporary files. No query while
     * the exchange was never on.
     */
    public function purge(float $deadline): int
    {
        if (! $this->features->seen()) {
            return 0;
        }

        $days = app(IntegrationSettings::class)->exchange_journal_days;
        $purged = $this->delete(fn () => ExchangeRun::query()
            ->where('state', ExchangeRunState::Unchanged->value)->where('started_at', '<', now()->subDays(min(self::UNCHANGED_DAYS, $days))), $deadline);
        $purged += $this->delete(fn () => ExchangeRun::query()->where('started_at', '<', now()->subDays($days)), $deadline);

        foreach (ExchangeSource::query()->get(['id', 'code']) as $source) {
            if (microtime(true) < $deadline) {
                $this->folder->prune($source);
            }
        }

        // IX-09: the files of the order export over the limit.
        if ($this->outbox->prunable()) {
            $this->outbox->prune();
        }

        foreach (glob($this->paths->root().'/.tmp/*') ?: [] as $file) {
            if (is_file($file) && filemtime($file) < now()->subDay()->getTimestamp()) {
                @unlink($file);
            }
        }

        return $purged;
    }

    /**
     * @param  callable(): Builder<ExchangeRun>  $query
     */
    private function delete(callable $query, float $deadline): int
    {
        $purged = 0;

        do {
            $ids = $query()->orderBy('id')->limit(self::PURGE_CHUNK)->pluck('id');
            $deleted = $ids->isEmpty() ? 0 : ExchangeRun::query()->whereKey($ids->all())->delete();
            $purged += $deleted;
        } while ($deleted === self::PURGE_CHUNK && microtime(true) < $deadline);

        return $purged;
    }
}
