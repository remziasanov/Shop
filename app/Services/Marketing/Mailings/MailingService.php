<?php

declare(strict_types=1);

namespace App\Services\Marketing\Mailings;

use App\Enums\AuditAction;
use App\Enums\MailingAudience;
use App\Enums\MailingPromoMode;
use App\Enums\MailingStatus;
use App\Enums\MarketingChannel;
use App\Enums\MarketingMessageStatus;
use App\Exceptions\MailingException;
use App\Jobs\PrepareMailing;
use App\Models\Mailing;
use App\Models\MarketingMessage;
use App\Models\PromoCode;
use App\Models\PromoLink;
use App\Models\User;
use App\Services\Marketing\MarketingFeatures;
use App\Services\Marketing\MarketingLimits;
use App\Services\Marketing\MarketingMailer;
use App\Services\Marketing\SendSchedule;
use App\Services\Promo\PromoBatchService;
use App\Services\Segments\SegmentReferences;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use App\Settings\ReengagementSettings;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * What staff do with a mailing after it is written (ML-16, ML-22): start, pause, resume, cancel, delete, copy. The
 * switch and the rights are checked here, whatever the pages show.
 */
final class MailingService
{
    /** ML-16: mailings being prepared or sent at once. */
    public const MAX_ACTIVE = 3;

    public function __construct(
        private readonly MarketingFeatures $features,
        private readonly PermissionService $permissions,
        private readonly AuditLogger $audit,
        private readonly MailingSaver $saver,
        private readonly MailingRecipients $recipients,
        private readonly MailingCodes $codes,
        private readonly MailingFigures $figures,
        private readonly SegmentReferences $references,
        private readonly MarketingLimits $limits,
        private readonly SendSchedule $schedule,
    ) {}

    public function allows(User $actor, string $permission): bool
    {
        return $this->features->isEnabled(Mailing::kind()) && $this->permissions->allows($actor, $permission);
    }

    /**
     * Why a start is refused; empty when it may go.
     *
     * @return list<string>
     */
    public function startProblems(Mailing $mailing): array
    {
        $problems = array_values($this->saver->problems($mailing, complete: true));

        if ($mailing->audience === MailingAudience::Segment && $mailing->segment_id !== null) {
            $segment = $mailing->segment()->first();
            $this->references->forget();

            if (! $this->features->segments()) {
                $problems[] = __('mailings.errors.segments_disabled');
            } elseif ($segment !== null && $this->references->needsFix($segment)) {
                $problems[] = __('mailings.errors.segment_broken');
            }
        }

        if ($this->activeCount($mailing->id) >= self::MAX_ACTIVE) {
            $problems[] = __('mailings.errors.too_many_active', ['max' => self::MAX_ACTIVE]);
        }

        if ($mailing->test_sent_at === null) {
            $problems[] = __('mailings.errors.no_test');
        }

        if ($problems !== []) {
            return $problems;
        }

        $count = $this->recipients->summaryOnce($mailing)['recipients'];

        if ($count === 0) {
            $problems[] = __('mailings.errors.no_recipients');
        } elseif ($count > MailingRecipients::MAX) {
            $problems[] = __('mailings.errors.too_many_recipients', ['count' => $count, 'max' => MailingRecipients::MAX]);
        } elseif ($mailing->promo_mode === MailingPromoMode::Personal && $count > PromoBatchService::MAX_COUNT) {
            $problems[] = __('mailings.errors.too_many_codes', ['count' => $count, 'max' => PromoBatchService::MAX_COUNT]);
        }

        return $problems;
    }

    /**
     * Things worth knowing before a start; they do not stop it (ML-16, ML-19).
     *
     * @param  array{recipients: int, channels: array<string, int>}  $summary
     * @return list<string>
     */
    public function warnings(Mailing $mailing, array $summary): array
    {
        $settings = app(ReengagementSettings::class);
        $warnings = [];
        $emails = $summary['channels'][MarketingChannel::Email->value] ?? 0;

        if ($settings->consent_page_id === null) {
            $warnings[] = __('mailings.warnings.no_consent_page');
        }

        if ($emails > 0 && ! app(MarketingMailer::class)->isSeparate()) {
            $warnings[] = __('mailings.warnings.main_mailbox');
        }

        if ($emails > $settings->email_per_day * $mailing->send_days) {
            $warnings[] = __('mailings.warnings.over_term', ['days' => $mailing->send_days]);
        }

        $code = $mailing->promo_mode === MailingPromoMode::Shared && $mailing->promo_code_id !== null ? PromoCode::query()->with('groups')->find($mailing->promo_code_id) : null;

        if ($code !== null) {
            if ($code->segment_id !== null && ($mailing->audience !== MailingAudience::Segment || $mailing->segment_id !== $code->segment_id)) {
                $warnings[] = __('mailings.warnings.code_segment');
            }

            if ($code->groups->isNotEmpty()) {
                $warnings[] = __('mailings.warnings.code_groups');
            }

            if ($code->ends_at !== null && $code->ends_at->lt(($mailing->scheduled_at ?? now())->copy()->addDays($this->days($emails)))) {
                $warnings[] = __('mailings.warnings.code_expires');
            }
        }

        // ML-19: personal codes live from the preparation, the letters leave by the limits.
        if ($mailing->promo_mode === MailingPromoMode::Personal) {
            $days = (int) ($mailing->promo_params['days'] ?? 14);

            if ($this->finishAt($emails, $this->sendingFrom($mailing))->gt(now()->addDays($days))) {
                $warnings[] = __('mailings.warnings.personal_codes_expire', ['days' => $days]);
            }
        }

        return $warnings;
    }

    /**
     * «3 ч» while it takes less than a day, «2 дн.» beyond that (ML-16), counted over the clock: the closed hours and
     * days of sending are part of the wait (ML-04).
     */
    public function estimate(int $emails, ?CarbonInterface $from = null): string
    {
        $from ??= now();
        $hours = max(1, (int) ceil($from->diffInSeconds($this->finishAt($emails, $from)) / 3600));

        return $hours > 24
            ? __('mailings.estimate.days', ['count' => (int) ceil($hours / 24)])
            : __('mailings.estimate.hours', ['count' => $hours]);
    }

    /** When the last of the letters leaves, within the limits and the sending hours. */
    public function finishAt(int $emails, CarbonInterface $from): CarbonInterface
    {
        $settings = app(ReengagementSettings::class);

        return $this->schedule->finishAt($from, $emails, $settings->email_per_hour, $settings->email_per_day);
    }

    /** The moment sending may begin: the scheduled one, or now. */
    public function sendingFrom(Mailing $mailing): CarbonInterface
    {
        return $mailing->scheduled_at !== null && $mailing->scheduled_at->isFuture() ? $mailing->scheduled_at : now();
    }

    /** Days the letters need at the current limits. */
    public function days(int $emails): int
    {
        return (int) ceil($emails / $this->limits->emailsPerDay());
    }

    /**
     * @throws AuthorizationException|MailingException
     */
    public function start(User $actor, Mailing $mailing, bool $tested): void
    {
        $this->authorize($actor, 'mailings.send');

        if (! $tested) {
            throw new MailingException(__('mailings.errors.no_test'));
        }

        DB::transaction(function () use ($actor, $mailing): void {
            $locked = $this->lock($mailing);

            if ($locked->status !== MailingStatus::Draft) {
                throw new MailingException(__('mailings.errors.not_draft'));
            }

            $problems = $this->startProblems($locked);

            if ($problems !== []) {
                throw new MailingException(implode(' ', $problems));
            }

            $token = (string) Str::uuid();
            $locked->forceFill([
                'status' => MailingStatus::Preparing,
                'started_by' => $actor->id,
                'started_at' => now(),
                // A moment that has passed means «now»; the term of sending counts from the start then.
                'scheduled_at' => $locked->scheduled_at !== null && $locked->scheduled_at->isFuture() ? $locked->scheduled_at : null,
                'finished_at' => null,
                'recipients_count' => 0,
                'totals' => null,
                'prepare_state' => ['token' => $token, 'step' => MailingPreparer::STEP_SEGMENT, 'beat' => now()->toIso8601String()],
                'version' => $locked->version + 1,
            ])->save();
            $this->record(AuditAction::MailingStarted, $actor, $locked, ['recipients' => $this->recipients->summaryOnce($locked)['recipients']]);
            PrepareMailing::dispatch($locked->id, $token)->afterCommit();
        });
    }

    public function pause(User $actor, Mailing $mailing): void
    {
        $this->authorize($actor, 'mailings.send');

        DB::transaction(function () use ($actor, $mailing): void {
            $locked = $this->lock($mailing);

            if ($locked->status !== MailingStatus::Sending) {
                throw new MailingException(__('mailings.errors.state'));
            }

            $locked->forceFill(['status' => MailingStatus::Paused, 'version' => $locked->version + 1])->save();
            $this->record(AuditAction::MailingPaused, $actor, $locked);
        });
    }

    public function resume(User $actor, Mailing $mailing): void
    {
        $this->authorize($actor, 'mailings.send');

        DB::transaction(function () use ($actor, $mailing): void {
            $locked = $this->lock($mailing);

            if ($locked->status !== MailingStatus::Paused) {
                throw new MailingException(__('mailings.errors.state'));
            }

            if ($this->activeCount($locked->id) >= self::MAX_ACTIVE) {
                throw new MailingException(__('mailings.errors.too_many_active', ['max' => self::MAX_ACTIVE]));
            }

            // Rows put aside while paused are due again at once; retries keep their own time.
            MarketingMessage::query()->where('mailing_id', $locked->id)->where('status', MarketingMessageStatus::Queued->value)
                ->where('attempts', 0)->where('not_before', '>', now())->update(['not_before' => $locked->scheduled_at]);
            $locked->forceFill(['status' => MailingStatus::Sending, 'version' => $locked->version + 1])->save();
            $this->record(AuditAction::MailingResumed, $actor, $locked);
        });
    }

    /**
     * ML-22: for good. Queued rows and those not being sent yet are cancelled, their personal codes switched off.
     */
    public function cancel(User $actor, Mailing $mailing): void
    {
        $this->authorize($actor, 'mailings.send');

        DB::transaction(function () use ($actor, $mailing): void {
            $locked = $this->lock($mailing);

            if (! in_array($locked->status, [MailingStatus::Preparing, MailingStatus::Sending, MailingStatus::Paused], true)) {
                throw new MailingException(__('mailings.errors.state'));
            }

            $cancelled = MarketingMessage::query()->where('mailing_id', $locked->id)->where(fn ($query) => $query
                ->where('status', MarketingMessageStatus::Queued->value)
                ->orWhere(fn ($query) => $query->where('status', MarketingMessageStatus::Sending->value)->whereNull('send_started_at')))
                ->update(['status' => MarketingMessageStatus::Cancelled->value, 'skip_reason' => null]);
            $this->codes->deactivateUnsent($locked->id);
            $locked->forceFill([
                'status' => MailingStatus::Cancelled,
                'finished_at' => now(),
                'recipients_count' => MarketingMessage::query()->where('mailing_id', $locked->id)->count(),
                'prepare_state' => null,
                'version' => $locked->version + 1,
            ]);
            $locked->forceFill(['totals' => $this->figures->journal($locked)])->save();
            $this->record(AuditAction::MailingCancelled, $actor, $locked, ['cancelled' => $cancelled]);
        });
    }

    public function delete(User $actor, Mailing $mailing): void
    {
        $this->authorize($actor, 'mailings.delete');

        DB::transaction(function () use ($actor, $mailing): void {
            $locked = $this->lock($mailing);

            if ($locked->status !== MailingStatus::Draft) {
                throw new MailingException(__('mailings.errors.delete_draft_only'));
            }

            $this->record(AuditAction::MailingDeleted, $actor, $locked);
            PromoLink::query()->where('mailing_id', $locked->id)->where('is_system', true)->delete();
            $locked->delete();
        });
    }

    /**
     * ML-14: a started mailing is not edited, it is copied into a new draft.
     */
    public function copy(User $actor, Mailing $mailing): Mailing
    {
        $this->authorize($actor, 'mailings.create');

        $copy = $mailing->replicate([
            'status', 'recipients_count', 'totals', 'prepare_state', 'test_sent_at', 'started_by', 'started_at', 'finished_at', 'version', 'scheduled_at',
        ]);
        $copy->name = mb_substr(__('mailings.copy_name', ['name' => $mailing->name]), 0, MailingSaver::NAME_LENGTH);
        $copy->code = $this->freeCode($mailing->code);
        $copy->created_by = $actor->id;
        $copy->forceFill(['status' => MailingStatus::Draft, 'version' => 1])->save();

        return $copy;
    }

    /**
     * Closes the finished demonstration mailing whose rows `shop:demo` wrote in their final states (NF-125): nothing is
     * prepared, queued or sent, so no switch is asked. Only `demo` drafts.
     */
    public function closeDemo(Mailing $mailing, CarbonInterface $startedAt, ?User $author): void
    {
        if ($mailing->status !== MailingStatus::Draft || ! str_starts_with($mailing->code, MailingSaver::DEMO_PREFIX)) {
            throw new InvalidArgumentException('Only demonstration mailings.');
        }

        $mailing->forceFill([
            'status' => MailingStatus::Sent,
            'recipients_count' => MarketingMessage::query()->where('mailing_id', $mailing->id)->count(),
            'started_by' => $author?->id,
            'started_at' => $startedAt,
            'finished_at' => $startedAt->copy()->addHour(),
        ]);
        $mailing->forceFill(['totals' => $this->figures->journal($mailing)])->save();
    }

    private function freeCode(string $code): string
    {
        for ($number = 2; ; $number++) {
            $candidate = substr($code, 0, 39 - strlen((string) $number)).'-'.$number;

            if (! Mailing::query()->where('code', $candidate)->exists()) {
                return $candidate;
            }
        }
    }

    private function activeCount(?int $except): int
    {
        return Mailing::query()->whereIn('status', [MailingStatus::Preparing->value, MailingStatus::Sending->value])
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))->count();
    }

    /**
     * The mutex of starts and resumes (the limit of active mailings), then the row itself.
     */
    private function lock(Mailing $mailing): Mailing
    {
        DB::table('settings')->where('group', ReengagementSettings::group())->where('name', 'mailings_enabled')->lockForUpdate()->first();

        return Mailing::query()->whereKey($mailing->id)->lockForUpdate()->firstOrFail();
    }

    private function authorize(User $actor, string $permission): void
    {
        if (! $this->allows($actor, $permission)) {
            throw new AuthorizationException;
        }
    }

    /**
     * @param  array<string, int>  $data
     */
    private function record(AuditAction $action, User $actor, Mailing $mailing, array $data = []): void
    {
        $this->audit->record($action, $actor, $mailing, $data + ['code' => $mailing->code, 'recipients' => $mailing->recipients_count]);
    }
}
