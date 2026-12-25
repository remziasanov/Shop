<?php

declare(strict_types=1);

namespace App\Services\Marketing\Mailings;

use App\Enums\MailingStatus;
use App\Enums\MarketingMessageStatus;
use App\Jobs\PrepareMailing;
use App\Models\Mailing;
use App\Models\MarketingMessage;
use App\Models\PromoLink;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The upkeep of mailings by `shop:mailings` and `shop:cleanup`: preparations that lost their job, mailings with an empty
 * queue (ML-21) and the system links of old ones (ML-18).
 */
final class MailingMaintenance
{
    public const STALE_MINUTES = 15;

    public const MAX_RESTARTS = 5;

    public const LINK_DAYS = 90;

    private const CHUNK = 500;

    public function __construct(private readonly MailingFigures $figures) {}

    /** @return int preparations started again */
    public function revive(): int
    {
        $revived = 0;

        foreach (Mailing::query()->where('status', MailingStatus::Preparing->value)->get() as $mailing) {
            $state = $mailing->prepare_state ?? [];
            $beat = isset($state['beat']) ? CarbonImmutable::parse((string) $state['beat']) : null;

            if ($beat !== null && $beat->gt(now()->subMinutes(self::STALE_MINUTES))) {
                continue;
            }

            $restarts = (int) ($state['restarts'] ?? 0) + 1;

            if ($restarts > self::MAX_RESTARTS) {
                // Resolved here: the preparer depends on the figures this class also uses.
                app(MailingPreparer::class)->fail($mailing->id, (string) ($state['token'] ?? ''), __('mailings.errors.prepare_failed'));

                continue;
            }

            $token = (string) Str::uuid();
            $mailing->forceFill(['prepare_state' => ['token' => $token, 'restarts' => $restarts, 'beat' => now()->toIso8601String()] + $state])->save();
            PrepareMailing::dispatch($mailing->id, $token);
            $revived++;
        }

        return $revived;
    }

    /**
     * A paused mailing is finished too once nothing waits: its rows have expired, so there is nothing to resume.
     *
     * @return int mailings finished
     */
    public function complete(): int
    {
        $finished = 0;
        $open = [MailingStatus::Sending, MailingStatus::Paused];
        $over = Mailing::query()->whereIn('status', array_map(fn (MailingStatus $status): string => $status->value, $open))
            ->whereNotExists(fn ($query) => $query->select(DB::raw('1'))->from('marketing_messages')
                ->whereColumn('marketing_messages.mailing_id', 'mailings.id')
                ->whereIn('marketing_messages.status', [MarketingMessageStatus::Queued->value, MarketingMessageStatus::Sending->value]))
            ->get();

        foreach ($over as $mailing) {
            $finished += DB::transaction(function () use ($mailing, $open): int {
                $locked = Mailing::query()->whereKey($mailing->id)->lockForUpdate()->first();

                if ($locked === null || ! in_array($locked->status, $open, true)
                    || MarketingMessage::query()->where('mailing_id', $locked->id)
                        ->whereIn('status', [MarketingMessageStatus::Queued->value, MarketingMessageStatus::Sending->value])->exists()) {
                    return 0;
                }

                $locked->forceFill(['status' => MailingStatus::Sent, 'finished_at' => now(), 'version' => $locked->version + 1]);
                $locked->forceFill(['totals' => $this->figures->journal($locked)])->save();

                return 1;
            });
        }

        return $finished;
    }

    /** ML-18, NF-117: system links of mailings finished 90 days ago lead nowhere any more. @return int links switched off */
    public function expireLinks(float $deadline): int
    {
        $expired = 0;

        while (microtime(true) < $deadline) {
            $ids = PromoLink::query()->where('is_system', true)->where('is_active', true)
                ->whereIn('mailing_id', Mailing::query()->whereNotNull('finished_at')->where('finished_at', '<', now()->subDays(self::LINK_DAYS))->select('id'))
                ->limit(self::CHUNK)->pluck('id')->all();

            if ($ids === []) {
                break;
            }

            $expired += PromoLink::query()->whereKey($ids)->update(['is_active' => false]);
        }

        return $expired;
    }
}
