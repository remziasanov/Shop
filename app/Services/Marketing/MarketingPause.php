<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Enums\AuditAction;
use App\Enums\MarketingChannel;
use App\Enums\MarketingMessageStatus;
use App\Enums\MarketingPauseReason;
use App\Enums\MarketingSkipReason;
use App\Models\MarketingMessage;
use App\Models\User;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use App\Settings\ReengagementSettings;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * ML-07: advertising mail stops after five server errors in a row or a rate limit answer: an hour the first time, a day
 * when it happens again within 24 hours. Service mail is not touched. Telegram 429 defers the Telegram channel.
 */
final class MarketingPause
{
    public const ERRORS_BEFORE_PAUSE = 5;

    /** Refusals of recipients in a row, with nothing delivered in between, that look like a refusal of the sender. */
    public const REFUSALS_BEFORE_PAUSE = 5;

    public function __construct(
        private readonly ReengagementState $state,
        private readonly PermissionService $permissions,
        private readonly AuditLogger $audit,
    ) {}

    public function emailPausedUntil(): ?CarbonInterface
    {
        return $this->active(app(ReengagementSettings::class)->email_paused_until);
    }

    public function telegramPausedUntil(): ?CarbonInterface
    {
        return $this->active(app(ReengagementSettings::class)->telegram_paused_until);
    }

    public function serverError(): void
    {
        $streak = app(ReengagementSettings::class)->email_error_streak + 1;

        if ($streak >= self::ERRORS_BEFORE_PAUSE) {
            $this->pauseEmail(MarketingPauseReason::Errors);

            return;
        }

        $this->state->write(['email_error_streak' => $streak]);
    }

    /**
     * The breaker that does not depend on the wording of the server: called after a refused row went back to the queue.
     */
    public function recipientRefused(): void
    {
        $streak = app(ReengagementSettings::class)->email_refusal_streak + 1;

        if ($streak >= self::REFUSALS_BEFORE_PAUSE) {
            $this->pauseEmail(MarketingPauseReason::Errors);

            return;
        }

        $this->state->write(['email_refusal_streak' => $streak]);
    }

    public function delivered(): void
    {
        $settings = app(ReengagementSettings::class);

        if ($settings->email_error_streak > 0 || $settings->email_refusal_streak > 0) {
            $this->state->write(['email_error_streak' => 0, 'email_refusal_streak' => 0]);
        }
    }

    /**
     * Refused rows waiting for a delivery to confirm them carry `recipient_rejected` while queued. While something is
     * wrong with sending as a whole, those refusals are not held against the addresses.
     */
    private function forgetRefusals(): void
    {
        MarketingMessage::query()
            ->whereIn('status', [MarketingMessageStatus::Queued->value, MarketingMessageStatus::Sending->value])
            ->where('skip_reason', MarketingSkipReason::RecipientRejected->value)
            ->update(['skip_reason' => null]);
    }

    public function pauseEmail(MarketingPauseReason $reason): void
    {
        $this->forgetRefusals();

        if ($this->emailPausedUntil() !== null) {
            return;
        }

        $last = app(ReengagementSettings::class)->email_last_paused_at;
        $repeated = $last !== null && CarbonImmutable::parse($last)->greaterThan(now()->subDay());
        $until = now()->addHours($repeated ? 24 : 1);

        $this->state->write([
            'email_paused_until' => $until->toIso8601String(),
            'email_pause_reason' => $reason->value,
            'email_last_paused_at' => now()->toIso8601String(),
            'email_error_streak' => 0,
            'email_refusal_streak' => 0,
        ]);

        $this->notifyStaff($until);
    }

    public function pauseTelegram(int $seconds): void
    {
        $this->state->write(['telegram_paused_until' => now()->addSeconds(max(1, $seconds))->toIso8601String()]);
    }

    /** The «Возобновить сейчас» button. */
    public function resume(User $actor): void
    {
        if (! $this->permissions->allows($actor, 'settings.reengagement.update')) {
            throw new AuthorizationException;
        }

        // The rows the pause held back are due again at once.
        $until = $this->emailPausedUntil();

        if ($until !== null) {
            MarketingMessage::query()
                ->where('channel', MarketingChannel::Email->value)
                ->where('status', MarketingMessageStatus::Queued->value)
                ->where('attempts', '>', 0)
                ->where('not_before', '<=', $until->copy()->addMinutes(MarketingSender::RETRY_MINUTES))
                ->update(['not_before' => null]);
        }

        $this->state->write(['email_paused_until' => null, 'email_pause_reason' => null, 'email_error_streak' => 0, 'email_refusal_streak' => 0]);
        $this->audit->record(AuditAction::MarketingPauseResumed, $actor);
    }

    private function active(?string $until): ?CarbonInterface
    {
        if ($until === null) {
            return null;
        }

        $time = CarbonImmutable::parse($until);

        return $time->isFuture() ? $time : null;
    }

    private function notifyStaff(CarbonInterface $until): void
    {
        DB::afterCommit(function () use ($until): void {
            try {
                $staff = User::query()->where('is_active', true)->limit(200)->get()
                    ->filter(fn (User $user): bool => $this->permissions->allows($user, 'settings.reengagement.update'));

                if ($staff->isNotEmpty()) {
                    Notification::make()->warning()
                        ->title(__('reengagement.pause.title', ['time' => $until->format('d.m.Y H:i')]))
                        ->sendToDatabase($staff);
                }
            } catch (Throwable $e) {
                report($e);
            }
        });
    }
}
