<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Enums\MailingStatus;
use App\Enums\MarketingChannel;
use App\Enums\MarketingMessageKind;
use App\Enums\MarketingMessageStatus;
use App\Enums\MarketingSkipReason;
use App\Jobs\SendMarketingMessage;
use App\Models\Mailing;
use App\Models\MarketingMessage;
use App\Services\Marketing\Mailings\MailingCodes;
use App\Services\Marketing\Mailings\MailingMaintenance;
use App\Services\Promo\PersonalPromoIssuer;
use App\Settings\ReengagementSettings;
use Illuminate\Support\Facades\DB;

/**
 * `shop:mailings` (ML-02): returns stuck rows to the queue, drops the outdated ones, takes as many queued rows as the
 * limits allow and queues one job for each. Sends nothing itself. The whole selection runs in one transaction under a
 * row lock, so two runs never share the same budget.
 */
final class MarketingDispatcher
{
    public const STUCK_MINUTES = 15;

    public const MAX_ATTEMPTS = 3;

    public function __construct(
        private readonly MarketingFeatures $features,
        private readonly SendSchedule $schedule,
        private readonly MarketingLimits $limits,
        private readonly MarketingPause $pause,
        private readonly ReengagementState $state,
        private readonly MailingMaintenance $mailings,
        private readonly MailingCodes $mailingCodes,
        private readonly PersonalPromoIssuer $issuer,
    ) {}

    /** @return int jobs queued */
    public function run(): int
    {
        $kinds = $this->features->enabledKinds();

        if ($kinds === []) {
            return 0;
        }

        $mailings = in_array(MarketingMessageKind::Mailing, $kinds, true);

        // A preparation that lost its job starts again at any hour (ML-16).
        if ($mailings) {
            $this->mailings->revive();
        }

        if (! $this->schedule->isOpen()) {
            return 0;
        }

        $taken = DB::transaction(function () use ($kinds): array {
            // A settings row is the mutex between two concurrent runs (MySQL; SQLite has one writer anyway). It must be
            // the first statement, so that the counts below see what the previous run committed.
            DB::table('settings')->where('group', ReengagementSettings::group())->where('name', 'email_per_hour')->lockForUpdate()->first();

            $this->reclaim();
            $this->expire();

            return $this->take($kinds);
        });

        foreach ($this->delayed($taken) as [$id, $minutes]) {
            SendMarketingMessage::dispatch($id)->delay($minutes > 0 ? now()->addMinutes($minutes) : null);
        }

        // ML-21: a mailing with nothing left in the queue is over.
        if ($mailings) {
            $this->mailings->complete();
        }

        $this->state->write(['mailings_last_run_at' => now()->toIso8601String()]);

        return count($taken);
    }

    /**
     * A row whose job never started sending goes back to the queue (the third time it fails); one that was cut off
     * while sending is never repeated (ML-06).
     */
    private function reclaim(): void
    {
        $limit = now()->subMinutes(self::STUCK_MINUTES);
        $stuck = fn () => MarketingMessage::query()->where('status', MarketingMessageStatus::Sending->value)
            ->whereNull('send_started_at')->where('claimed_at', '<', $limit);

        $stuck()->where('attempts', '>=', self::MAX_ATTEMPTS - 1)
            ->update(['status' => MarketingMessageStatus::Failed->value, 'attempts' => self::MAX_ATTEMPTS, 'error' => 'stuck']);
        $stuck()->update(['status' => MarketingMessageStatus::Queued->value, 'claimed_at' => null, 'attempts' => DB::raw('attempts + 1')]);

        MarketingMessage::query()->where('status', MarketingMessageStatus::Sending->value)
            ->where('send_started_at', '<', now()->subHour())
            ->update(['status' => MarketingMessageStatus::Unknown->value]);
    }

    /**
     * ML-04: rows that waited longer than their kind allows, of switched-off kinds too.
     */
    private function expire(): void
    {
        $skip = ['status' => MarketingMessageStatus::Skipped->value, 'skip_reason' => MarketingSkipReason::Expired->value];

        foreach (MarketingMessageKind::cases() as $kind) {
            if ($kind->ttlHours() !== null) {
                $outdated = MarketingMessage::query()->where('status', MarketingMessageStatus::Queued->value)->where('kind', $kind->value)
                    ->where('created_at', '<', now()->subHours($kind->ttlHours()));
                // A retried row may carry a personal code: it is released with the row.
                $coded = $this->issuer->mayHoldCode(clone $outdated)->get();
                $outdated->update($skip);
                $coded->each(fn (MarketingMessage $message) => app(MarketingComposers::class)->for($kind)?->abandon($message));
            }
        }

        $mailingIds = MarketingMessage::query()->where('status', MarketingMessageStatus::Queued->value)
            ->whereNotNull('mailing_id')->distinct()->pluck('mailing_id');

        foreach (Mailing::query()->whereKey($mailingIds)->get(['id', 'send_days', 'scheduled_at', 'started_at', 'created_at']) as $mailing) {
            $from = $mailing->scheduled_at ?? $mailing->started_at ?? $mailing->created_at;

            if ($from !== null && $from->copy()->addDays($mailing->send_days)->isPast()) {
                MarketingMessage::query()->where('status', MarketingMessageStatus::Queued->value)->where('mailing_id', $mailing->id)->update($skip);
                $this->mailingCodes->deactivateUnsent($mailing->id);
            }
        }
    }

    /**
     * Claims queued rows by priority then id within the budget of each channel (ML-02, ML-03).
     *
     * @param  list<MarketingMessageKind>  $kinds
     * @return list<array{0: int, 1: MarketingChannel}> ids claimed, in order
     */
    private function take(array $kinds): array
    {
        $budgets = [
            MarketingChannel::Email->value => $this->pause->emailPausedUntil() === null ? $this->limits->emailBudget() : 0,
            MarketingChannel::Telegram->value => $this->pause->telegramPausedUntil() === null ? $this->limits->telegramBudget() : 0,
        ];
        $candidates = collect();

        foreach ($budgets as $channel => $budget) {
            if ($budget <= 0) {
                continue;
            }

            $candidates = $candidates->concat(MarketingMessage::query()
                ->where('status', MarketingMessageStatus::Queued->value)
                ->where('channel', $channel)
                ->whereIn('kind', array_map(fn (MarketingMessageKind $kind): string => $kind->value, $kinds))
                ->where(fn ($query) => $query->whereNull('not_before')->orWhere('not_before', '<=', now()))
                // ML-22: rows of a mailing that is paused or still being prepared do not take a place in the run.
                ->where(fn ($query) => $query->whereNull('mailing_id')->orWhereIn('mailing_id', Mailing::query()
                    ->where('status', MailingStatus::Sending->value)->select('id')))
                ->orderBy('priority')->orderBy('id')
                ->limit(min($budget, MarketingLimits::MAX_PER_RUN))
                ->get(['id', 'priority', 'channel']));
        }

        $taken = [];

        foreach ($candidates->sortBy([['priority', 'asc'], ['id', 'asc']])->take(MarketingLimits::MAX_PER_RUN) as $row) {
            // The conditional update makes one job per row.
            $claimed = MarketingMessage::query()->whereKey($row->id)->where('status', MarketingMessageStatus::Queued->value)->update([
                'status' => MarketingMessageStatus::Sending->value,
                'claimed_at' => now(),
                'send_started_at' => null,
            ]);

            if ($claimed === 1) {
                $taken[] = [$row->id, $row->channel];
            }
        }

        return $taken;
    }

    /**
     * Telegram rows are spread over the minutes of the run to keep the per-minute limit.
     *
     * @param  list<array{0: int, 1: MarketingChannel}>  $taken
     * @return list<array{0: int, 1: int}> id and delay in minutes
     */
    private function delayed(array $taken): array
    {
        $perMinute = max(1, app(ReengagementSettings::class)->telegram_per_minute);
        $telegram = 0;
        $result = [];

        foreach ($taken as [$id, $channel]) {
            $result[] = [$id, $channel === MarketingChannel::Telegram ? intdiv($telegram++, $perMinute) : 0];
        }

        return $result;
    }
}
