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

    /** The last attempts among which that many refusals also pause the mail. */
    public const WINDOW = 10;

    /** Refusals in the window from which no address is marked: the server may be refusing us, not them. */
    public const HOLD_REFUSALS = 3;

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
        $changes = $this->state->modify(['email_error_streak', 'email_recent_outcomes'], function (array $now): array {
            $write = ['email_error_streak' => (int) ($now['email_error_streak'] ?? 0) + 1];

            return $write + $this->outcome((string) ($now['email_recent_outcomes'] ?? ''), false);
        });

        if ($changes['email_error_streak'] >= self::ERRORS_BEFORE_PAUSE) {
            $this->pauseEmail(MarketingPauseReason::Errors);
        }
    }

    /**
     * The breaker that does not depend on the wording of the server: called after a refused row went back to the queue.
     * It trips on refusals in a row and on their share of the last attempts. A row counts once, on its first refusal;
     * every refusal starts the wait for deliveries anew.
     */
    public function recipientRefused(bool $first): void
    {
        $changes = $this->state->modify(['email_refusal_streak', 'email_recent_outcomes'], function (array $now) use ($first): array {
            $write = ['email_refusal_deliveries' => 0];

            if (! $first) {
                return $write;
            }

            return $write + ['email_refusal_streak' => (int) ($now['email_refusal_streak'] ?? 0) + 1]
                + $this->outcome((string) ($now['email_recent_outcomes'] ?? ''), true);
        });

        if (($changes['email_refusal_streak'] ?? 0) >= self::REFUSALS_BEFORE_PAUSE
            || substr_count($changes['email_recent_outcomes'] ?? '', '1') >= self::REFUSALS_BEFORE_PAUSE) {
            $this->pauseEmail(MarketingPauseReason::Errors);
        }
    }

    public function delivered(): void
    {
        // Nothing to reset, as far as this job has read: no query on the usual path (NF-118).
        $settings = app(ReengagementSettings::class);

        if ($settings->email_error_streak === 0 && $settings->email_refusal_streak === 0 && ! str_contains($settings->email_recent_outcomes, '1')) {
            return;
        }

        $this->state->modify(['email_error_streak', 'email_refusal_streak', 'email_recent_outcomes'], function (array $now): array {
            $write = [];

            if (($now['email_error_streak'] ?? 0) > 0 || ($now['email_refusal_streak'] ?? 0) > 0) {
                $write = ['email_error_streak' => 0, 'email_refusal_streak' => 0];
            }

            return $write + $this->outcome((string) ($now['email_recent_outcomes'] ?? ''), false);
        });
    }

    /**
     * Counts a delivery while refusals wait to be confirmed.
     *
     * @return int|null deliveries since the last refusal, null when nothing waits
     */
    public function deliveryAfterRefusal(): ?int
    {
        // Read with the settings of the job: a refusal another worker adds meanwhile waits for a later delivery.
        if (app(ReengagementSettings::class)->email_refusal_deliveries < 0) {
            return null;
        }

        $changes = $this->state->modify(['email_refusal_deliveries'], function (array $now): array {
            $count = (int) ($now['email_refusal_deliveries'] ?? -1);

            return $count < 0 ? [] : ['email_refusal_deliveries' => $count + 1];
        });

        return $changes['email_refusal_deliveries'] ?? null;
    }

    /** The share of refusals among the last attempts is too high to blame the addresses. */
    public function refusalRateHigh(): bool
    {
        return substr_count(app(ReengagementSettings::class)->email_recent_outcomes, '1') >= self::HOLD_REFUSALS;
    }

    public function refusalsSettled(): void
    {
        $this->state->write(['email_refusal_deliveries' => -1]);
    }

    /**
     * The window of the last attempts. Without a refusal in it there is nothing to push out, so nothing is written.
     *
     * @return array<string, string>
     */
    private function outcome(string $window, bool $refused): array
    {
        if (! $refused && ! str_contains($window, '1')) {
            return [];
        }

        return ['email_recent_outcomes' => substr($window.($refused ? '1' : '0'), -self::WINDOW)];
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
            'email_recent_outcomes' => '',
            'email_refusal_deliveries' => -1,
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

        $this->state->write([
            'email_paused_until' => null, 'email_pause_reason' => null, 'email_error_streak' => 0, 'email_refusal_streak' => 0,
            'email_recent_outcomes' => '', 'email_refusal_deliveries' => -1,
        ]);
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
