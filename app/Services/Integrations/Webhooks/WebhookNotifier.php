<?php

declare(strict_types=1);

namespace App\Services\Integrations\Webhooks;

use App\Enums\WebhookDisableReason;
use App\Enums\WebhookFailure;
use App\Jobs\SendWebhookAlert;
use App\Services\Notifications\JobFanOut;
use App\Services\Notifications\TelegramNotifier;
use App\Settings\NotificationSettings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Throwable;

/**
 * WH-08: one notice to the owner about a switched off address, to the notification addresses and the work chat, if they
 * are on. It carries the name of the address and its host, never the URL or the secret.
 */
final class WebhookNotifier
{
    public function disabled(string $name, string $host, WebhookDisableReason $reason, ?WebhookFailure $failure): void
    {
        try {
            $settings = app(NotificationSettings::class);
            /** @var list<ShouldQueue> $jobs */
            $jobs = [];
            $params = [
                'name' => $name,
                'host' => $host,
                'reason' => __('integrations.webhooks.disable_reasons.'.$reason->value),
                'error' => $failure === null ? '—' : __('integrations.webhooks.failures.'.$failure->value),
            ];

            if ($settings->notify_shop_email) {
                foreach (array_unique(array_filter($settings->notify_emails)) as $email) {
                    $jobs[] = new SendWebhookAlert(SendWebhookAlert::MAIL, $email, $params);
                }
            }

            if ($settings->notify_shop_telegram && app(TelegramNotifier::class)->isEnabled()) {
                $jobs[] = new SendWebhookAlert(SendWebhookAlert::TELEGRAM, null, $params);
            }

            JobFanOut::dispatch($jobs);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
