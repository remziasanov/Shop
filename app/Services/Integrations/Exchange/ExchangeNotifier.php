<?php

declare(strict_types=1);

namespace App\Services\Integrations\Exchange;

use App\Jobs\SendExchangeAlert;
use App\Services\Notifications\JobFanOut;
use App\Services\Notifications\TelegramNotifier;
use App\Settings\NotificationSettings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Throwable;

/**
 * IX-09: one service notice to the shop (mail and the work chat, if they are on) about an import stopped by a safeguard,
 * a source that is unreachable, unreadable or paused. It names the source, never its address or its secret.
 */
final class ExchangeNotifier
{
    public const HALTED = 'halted';

    public const UNREACHABLE = 'unreachable';

    public const PAUSED = 'paused';

    public const UNREADABLE = 'unreadable';

    public function notify(string $event, string $name, string $detail): void
    {
        try {
            $settings = app(NotificationSettings::class);
            /** @var list<ShouldQueue> $jobs */
            $jobs = [];
            $params = ['event' => $event, 'name' => $name, 'detail' => $detail];

            if ($settings->notify_shop_email) {
                foreach (array_unique(array_filter($settings->notify_emails)) as $email) {
                    $jobs[] = new SendExchangeAlert(SendExchangeAlert::MAIL, $email, $params);
                }
            }

            if ($settings->notify_shop_telegram && app(TelegramNotifier::class)->isEnabled()) {
                $jobs[] = new SendExchangeAlert(SendExchangeAlert::TELEGRAM, null, $params);
            }

            JobFanOut::dispatch($jobs);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
