<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Enums\MarketingChannel;
use App\Enums\MarketingMessageKind;
use App\Enums\MarketingMessageStatus;
use App\Enums\MarketingPauseReason;
use App\Enums\MarketingSkipReason;
use App\Enums\TelegramMessageKind;
use App\Enums\TelegramMessageStatus;
use App\Mail\MarketingMail;
use App\Models\Customer;
use App\Models\MarketingMessage;
use App\Models\TelegramMessage;
use App\Services\Notifications\MailDeliveryException;
use App\Services\Telegram\TelegramApiException;
use App\Services\Telegram\TelegramBotSetup;
use App\Services\Telegram\TelegramClient;
use App\Services\Telegram\TelegramRateLimitedException;
use App\Settings\ReengagementSettings;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * The work of one `SendMarketingMessage` job (ML-06): checks the row, the switches, the window, the consent and the
 * conditions of its kind, then sends once. Consent is read from the database here, not taken from the job.
 */
final class MarketingSender
{
    public const RETRY_MINUTES = 15;

    /** Refused rows confirmed by one delivery at most; the breaker keeps far fewer waiting. */
    private const CONFIRM_LIMIT = 50;

    public function __construct(
        private readonly MarketingFeatures $features,
        private readonly SendSchedule $schedule,
        private readonly MarketingPause $pause,
        private readonly MarketingEligibility $eligibility,
        private readonly MarketingComposers $composers,
        private readonly MailFailureClassifier $classifier,
        private readonly MarketingMailer $mailer,
        private readonly DeliveryFailures $failures,
        private readonly TelegramMarketingMessage $telegram,
        private readonly RefusalMemory $refusals,
    ) {}

    public function send(int $messageId): void
    {
        $message = MarketingMessage::query()->find($messageId);

        if ($message === null || $message->status !== MarketingMessageStatus::Sending) {
            return;
        }

        if ($message->send_started_at !== null) {
            // An earlier try was cut off while sending: better not delivered than delivered twice.
            $this->set($message, ['status' => MarketingMessageStatus::Unknown->value]);

            return;
        }

        if (! $this->features->consent()) {
            $this->skip($message, MarketingSkipReason::ConsentDisabled);

            return;
        }

        if (! $this->features->isEnabled($message->kind)) {
            // ML-13: rows of switched-off mailings wait; a switched-off cart reminder or chain drops them.
            $message->kind === MarketingMessageKind::Mailing ? $this->release($message) : $this->skip($message, MarketingSkipReason::FeatureDisabled);

            return;
        }

        $paused = $message->channel === MarketingChannel::Email ? $this->pause->emailPausedUntil() : $this->pause->telegramPausedUntil();

        if ($paused !== null || ! $this->schedule->isOpen()) {
            $this->release($message);

            return;
        }

        if ($this->isExpired($message)) {
            $this->skip($message, MarketingSkipReason::Expired);

            return;
        }

        $customer = Customer::query()->with('telegramAccount')->find($message->customer_id);

        if ($customer === null) {
            $this->skip($message, MarketingSkipReason::Anonymized);

            return;
        }

        $reason = $this->eligibility->check($customer, $message->channel);

        if ($reason !== null) {
            $this->skip($message, $reason);

            return;
        }

        $composer = $this->composers->for($message->kind);
        $content = $composer?->compose($message, $customer) ?? MarketingSkipReason::NoContent;

        if ($content instanceof MarketingSkipReason) {
            $this->skip($message, $content);

            return;
        }

        if ($content instanceof MarketingDeferred) {
            // Later, so that deferred rows do not fill every run.
            $this->release($message, now()->addMinutes(self::RETRY_MINUTES));

            return;
        }

        $message->channel === MarketingChannel::Email
            ? $this->sendMail($message, $customer, $content)
            : $this->sendTelegram($message, $customer, $content);
    }

    /** The job died (timeout, fatal): a row that was being sent is never repeated. */
    public function interrupted(int $messageId): void
    {
        MarketingMessage::query()->whereKey($messageId)->where('status', MarketingMessageStatus::Sending->value)
            ->whereNotNull('send_started_at')->update(['status' => MarketingMessageStatus::Unknown->value]);
    }

    private function sendMail(MarketingMessage $message, Customer $customer, MarketingContent $content): void
    {
        if (! $this->claim($message)) {
            return;
        }

        try {
            Mail::mailer($this->mailer->name())->to($customer->email)->send(new MarketingMail(
                $content,
                UnsubscribeLinks::email($customer, $message->id),
                app(ReengagementSettings::class)->ad_label,
            ));
        } catch (Throwable $e) {
            $this->mailFailed($message, $customer, $e);

            return;
        }

        $this->sent($message);
        // Nothing to reset for almost every address: no query then (NF-118).
        if ($customer->marketing_email_failures > 0) {
            $this->failures->delivered($customer->id);
        }

        // A delivery shows that the server accepts us, so refusals before it may be about their addresses.
        $this->confirmRefusals($customer->id);

        $this->pause->delivered();
    }

    private function mailFailed(MarketingMessage $message, Customer $customer, Throwable $e): void
    {
        $error = mb_substr(MailDeliveryException::mask($e->getMessage()), 0, 255);

        match ($this->classifier->classify($e)) {
            MailFailure::Limit => $this->limited($message, $error),
            MailFailure::Recipient => $this->rejected($message, $error),
            MailFailure::Temporary, MailFailure::Server => $this->serverError($message, $error),
            MailFailure::Ambiguous => $this->ambiguous($message, $error),
        };
    }

    private function limited(MarketingMessage $message, string $error): void
    {
        $this->pause->pauseEmail(MarketingPauseReason::Limit);

        // The row counts an attempt and comes back only after the pause, behind the rows that wait meanwhile: one
        // recipient cannot hold the queue (ML-07).
        $resume = $this->pause->emailPausedUntil() ?? now();
        $this->retry($message, $error, $resume->copy()->addMinutes(self::RETRY_MINUTES));
    }

    /**
     * ML-07, SB-12: a refusal of the recipient is not held against the address at once: the same words may be the
     * server refusing us. The row waits with `recipient_rejected` and an attempt counted until deliveries confirm it
     * ({@see confirmRefusals()}); a run or a high share of refusals pauses the mail and they are forgotten. A row that
     * runs out of attempts unconfirmed fails without marking the customer. While a pause is active in the database
     * nothing is held against the address.
     */
    private function rejected(MarketingMessage $message, string $error): void
    {
        $attempts = $message->attempts + 1;
        // Another worker may have paused the mail meanwhile.
        app(ReengagementSettings::class)->refresh();
        $paused = $this->pause->emailPausedUntil();
        $reason = $paused === null ? MarketingSkipReason::RecipientRejected : null;

        if ($attempts >= MarketingDispatcher::MAX_ATTEMPTS) {
            $this->set($message, [
                'status' => MarketingMessageStatus::Failed->value,
                'skip_reason' => $reason?->value,
                'attempts' => $attempts,
                'error' => $error,
            ]);
            $this->abandon($message);
        } else {
            $this->release($message, ($paused ?? now())->copy()->addMinutes(self::RETRY_MINUTES), $error, $attempts, $reason);
        }

        if ($paused === null) {
            $this->refusals->remember($message->id);
            $this->pause->recipientRefused($attempts === 1);
        }
    }

    /**
     * Refused rows of other customers fail for good and count against their addresses (SB-12). One delivery confirms
     * only what this worker run saw refused; a refusal from an earlier run needs two deliveries.
     */
    private function confirmRefusals(int $deliveredTo): void
    {
        $deliveries = $this->pause->deliveryAfterRefusal();

        // ML-07: the refused rows keep waiting; more deliveries push the refusals out of the window.
        if ($deliveries === null || $this->pause->refusalRateHigh()) {
            return;
        }

        $waiting = MarketingMessage::query()
            ->where('status', MarketingMessageStatus::Queued->value)
            ->where('skip_reason', MarketingSkipReason::RecipientRejected->value)
            ->orderBy('id')->limit(self::CONFIRM_LIMIT)->get();

        if ($deliveries < 2) {
            $waiting = $waiting->filter(fn (MarketingMessage $row): bool => $this->refusals->has($row->id));
        }

        foreach ($waiting as $row) {
            // The address of this delivery works: nothing to hold against it.
            if ($row->customer_id === $deliveredTo) {
                $this->set($row, ['skip_reason' => null]);

                continue;
            }

            $this->set($row, ['status' => MarketingMessageStatus::Failed->value]);
            $this->abandon($row);
            $this->failures->rejected($row->customer_id);
        }

        if ($deliveries >= 2) {
            $this->pause->refusalsSettled();
        }
    }

    private function serverError(MarketingMessage $message, string $error): void
    {
        $this->pause->serverError();
        $this->retry($message, $error);
    }

    private function ambiguous(MarketingMessage $message, string $error): void
    {
        $this->pause->serverError();
        $this->set($message, ['status' => MarketingMessageStatus::Unknown->value, 'error' => $error]);
    }

    private function sendTelegram(MarketingMessage $message, Customer $customer, MarketingContent $content): void
    {
        $account = $customer->telegramAccount;

        if ($account === null) {
            $this->skip($message, MarketingSkipReason::NoTelegram);

            return;
        }

        if (! app(TelegramBotSetup::class)->isConnected()) {
            $this->release($message, now()->addMinutes(self::RETRY_MINUTES));

            return;
        }

        // TN-07: the row of the Telegram log, keyed as the outbox row. Inserted first, read only after a repeat (NF-118).
        $row = TelegramMessage::query()->createOrFirst(['dedupe_key' => $message->dedupe_key], [
            'telegram_account_id' => $account->id,
            'kind' => TelegramMessageKind::Marketing,
            'status' => TelegramMessageStatus::Queued,
        ]);

        if ($row->status === TelegramMessageStatus::Sent) {
            $this->set($message, ['status' => MarketingMessageStatus::Sent->value, 'sent_at' => $row->sent_at ?? now()]);

            return;
        }

        if (! $this->claim($message)) {
            return;
        }

        try {
            $result = app(TelegramClient::class)->sendMessage((string) $account->telegram_user_id, $this->telegram->text($content), [
                'reply_markup' => $this->telegram->markup($content),
            ]);
        } catch (TelegramRateLimitedException $e) {
            $wait = $e->retryAfter ?? 5;
            $this->pause->pauseTelegram($wait);
            $this->release($message, now()->addSeconds($wait));

            return;
        } catch (TelegramApiException $e) {
            $error = mb_substr($e->getMessage(), 0, 255);
            $row->forceFill(['status' => TelegramMessageStatus::Failed, 'error' => mb_substr($error, 0, 250)])->save();

            // TG-10: the client has already marked the account of a permanent error; only a real block is named so.
            if ($e->isForbidden()) {
                $this->skip($message, MarketingSkipReason::BotBlocked);
            } elseif ($e->status === null) {
                // A lost answer: the message may have arrived.
                $this->set($message, ['status' => MarketingMessageStatus::Unknown->value, 'error' => $error]);
            } elseif ($e->status >= 500) {
                $this->retry($message, $error);
            } else {
                $this->set($message, ['status' => MarketingMessageStatus::Failed->value, 'error' => $error]);
                $this->abandon($message);
            }

            return;
        }

        $messageId = $result['message_id'] ?? null;
        $row->forceFill([
            'status' => TelegramMessageStatus::Sent,
            'message_id' => is_numeric($messageId) ? (int) $messageId : null,
            'sent_at' => now(),
            'error' => null,
        ])->save();
        $this->sent($message);
    }

    private function isExpired(MarketingMessage $message): bool
    {
        $hours = $message->kind->ttlHours();

        if ($hours !== null) {
            return $message->created_at !== null && $message->created_at->lt(now()->subHours($hours));
        }

        $mailing = $message->mailing;

        if ($mailing === null) {
            return false;
        }

        $from = $mailing->scheduled_at ?? $mailing->started_at ?? $message->created_at;

        return $from !== null && $from->copy()->addDays($mailing->send_days)->isPast();
    }

    /** Marks the moment sending starts; only one job wins. */
    private function claim(MarketingMessage $message): bool
    {
        return MarketingMessage::query()->whereKey($message->id)
            ->where('status', MarketingMessageStatus::Sending->value)
            ->whereNull('send_started_at')
            ->update(['send_started_at' => now()]) === 1;
    }

    private function sent(MarketingMessage $message): void
    {
        $this->set($message, ['status' => MarketingMessageStatus::Sent->value, 'skip_reason' => null, 'sent_at' => now(), 'error' => null]);
    }

    private function skip(MarketingMessage $message, MarketingSkipReason $reason): void
    {
        $this->set($message, ['status' => MarketingMessageStatus::Skipped->value, 'skip_reason' => $reason->value]);
        $this->abandon($message);
    }

    private function retry(MarketingMessage $message, string $error, ?CarbonInterface $notBefore = null): void
    {
        $attempts = $message->attempts + 1;

        if ($attempts >= MarketingDispatcher::MAX_ATTEMPTS) {
            $this->set($message, ['status' => MarketingMessageStatus::Failed->value, 'attempts' => $attempts, 'error' => $error]);
            $this->abandon($message);

            return;
        }

        $this->release($message, $notBefore ?? now()->addMinutes(self::RETRY_MINUTES), $error, $attempts);
    }

    private function release(MarketingMessage $message, ?CarbonInterface $notBefore = null, ?string $error = null, ?int $attempts = null, ?MarketingSkipReason $reason = null): void
    {
        $this->set($message, [
            'status' => MarketingMessageStatus::Queued->value,
            'skip_reason' => $reason?->value,
            'claimed_at' => null,
            'send_started_at' => null,
            'not_before' => $notBefore ?? $message->not_before,
            'error' => $error,
            'attempts' => $attempts ?? $message->attempts,
        ]);
    }

    private function abandon(MarketingMessage $message): void
    {
        $this->composers->for($message->kind)?->abandon($message);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function set(MarketingMessage $message, array $values): void
    {
        // A row cancelled while its job was running stays cancelled (ML-22).
        MarketingMessage::query()->whereKey($message->id)->where('status', '!=', MarketingMessageStatus::Cancelled->value)->update($values);
    }
}
