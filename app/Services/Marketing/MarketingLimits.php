<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Enums\MarketingChannel;
use App\Enums\MarketingMessageStatus;
use App\Models\MarketingMessage;
use App\Settings\ReengagementSettings;

/**
 * ML-03: hourly, daily and per-minute limits, counted from the outbox (never from the cache).
 */
final class MarketingLimits
{
    /** NF-117: send jobs one run may queue (500 letters an hour). */
    public const MAX_PER_RUN = 42;

    public const RUN_MINUTES = 5;

    /** @return int letters this run may take */
    public function emailBudget(): int
    {
        $settings = app(ReengagementSettings::class);
        $sending = $this->sending(MarketingChannel::Email);
        $budget = min(
            $settings->email_per_hour - $this->sentSince(MarketingChannel::Email, 60) - $sending,
            $settings->email_per_day - $this->sentSince(MarketingChannel::Email, 1440) - $sending,
            (int) ceil($settings->email_per_hour / 12),
        );

        return max(0, $budget);
    }

    public function telegramBudget(): int
    {
        $perMinute = app(ReengagementSettings::class)->telegram_per_minute;

        return max(0, $perMinute * self::RUN_MINUTES - $this->sentSince(MarketingChannel::Telegram, self::RUN_MINUTES) - $this->sending(MarketingChannel::Telegram));
    }

    /**
     * Messages handed to the server in the window, whatever came of it: an `unknown` one may well have arrived.
     */
    public function sentSince(MarketingChannel $channel, int $minutes): int
    {
        return MarketingMessage::query()->where('channel', $channel->value)->where('send_started_at', '>', now()->subMinutes($minutes))->count();
    }

    /**
     * The numbers under the limit fields.
     *
     * @return array{hour: int, day: int, queued: int, hours: int}
     */
    public function status(): array
    {
        $settings = app(ReengagementSettings::class);
        $queued = MarketingMessage::query()->where('status', MarketingMessageStatus::Queued->value)->where('channel', MarketingChannel::Email->value)->count();
        $perDay = $this->emailsPerDay();

        return [
            'hour' => $this->sentSince(MarketingChannel::Email, 60),
            'day' => $this->sentSince(MarketingChannel::Email, 1440),
            'queued' => $queued,
            'hours' => $queued === 0 ? 0 : (int) ceil($queued / max(1, $perDay) * 24),
        ];
    }

    /** Letters one day can carry within the limits and the sending hours. */
    public function emailsPerDay(): int
    {
        $settings = app(ReengagementSettings::class);

        return max(1, min($settings->email_per_day, $settings->email_per_hour * $this->windowHours()));
    }

    /** Claimed rows whose job has not started sending yet (the started ones are counted by their time). */
    private function sending(MarketingChannel $channel): int
    {
        return MarketingMessage::query()->where('status', MarketingMessageStatus::Sending->value)->where('channel', $channel->value)
            ->whereNull('send_started_at')->count();
    }

    private function windowHours(): int
    {
        $settings = app(ReengagementSettings::class);

        return max(1, (int) substr($settings->send_to, 0, 2) - (int) substr($settings->send_from, 0, 2));
    }
}
