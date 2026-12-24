<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\SendMailNotification;
use App\Jobs\SendTelegramNotification;
use App\Services\Notifications\TelegramNotifier;
use App\Services\Warehouse\LowStockDigest;
use App\Settings\NotificationSettings;
use App\Settings\WarehouseSettings;
use Illuminate\Console\Command;

/**
 * LS-06, NF-108: `shop:low-stock`, hourly. Sends the digest once a day, at the first run not earlier than the chosen
 * hour of a chosen weekday. Ends at once, without queries of the catalog, while the thresholds or both channels are off.
 */
class LowStockCommand extends Command
{
    protected $signature = 'shop:low-stock';

    protected $description = 'Send the daily «low stock» digest to the staff (LS-06)';

    public function handle(
        WarehouseSettings $settings,
        NotificationSettings $mail,
        TelegramNotifier $telegram,
        LowStockDigest $digests,
    ): int {
        if (! $settings->low_stock_enabled || (! $settings->low_stock_digest_mail && ! $settings->low_stock_digest_telegram)) {
            $this->line(__('warehouse.command.off'));

            return self::SUCCESS;
        }

        $now = now();
        $today = $now->toDateString();

        if ($now->hour < $settings->low_stock_hour
            || ! in_array($now->dayOfWeekIso, array_map('intval', $settings->low_stock_weekdays), true)
            || $settings->low_stock_digest_sent_on === $today) {
            $this->line(__('warehouse.command.not_due'));

            return self::SUCCESS;
        }

        $digest = $digests->build();
        // The day is taken before sending: a crash later must not send it again every hour.
        $settings->low_stock_digest_sent_on = $today;
        $settings->save();

        if ($settings->low_stock_skip_empty && $digests->isEmpty($digest)) {
            $this->line(__('warehouse.command.empty'));

            return self::SUCCESS;
        }

        $channels = [];

        if ($settings->low_stock_digest_mail) {
            $recipients = $settings->low_stock_recipients !== [] ? $settings->low_stock_recipients : $mail->notify_emails;

            foreach (array_unique(array_filter($recipients)) as $email) {
                SendMailNotification::dispatch(0, SendMailNotification::LOW_STOCK, $email, $today, $digest);
                $channels['mail'] = 'e-mail';
            }
        }

        if ($settings->low_stock_digest_telegram && $telegram->isEnabled()) {
            SendTelegramNotification::dispatch(0, SendTelegramNotification::LOW_STOCK, $digests->telegramHtml($digest), $today);
            $channels['telegram'] = 'Telegram';
        }

        $this->line(__('warehouse.command.sent', ['channels' => $channels === [] ? '—' : implode(', ', $channels)]));

        return self::SUCCESS;
    }
}
