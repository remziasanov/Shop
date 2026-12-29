<?php

declare(strict_types=1);

namespace App\Services\B2b\PriceLists;

use App\Jobs\SendPriceListNotice;
use App\Models\PriceList;
use App\Services\Notifications\JobFanOut;
use App\Services\Notifications\TelegramNotifier;
use App\Services\Pricing\ContractPrices;
use App\Settings\B2bSettings;
use App\Settings\NotificationSettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;

/**
 * CP-07, NF-175: one notice to the shop `contract_expiry_notice_days` before a price list ends, a step of `shop:b2b`.
 * Only queues jobs, in batches; nothing but the settings is read while contract prices are off or the term is 0.
 */
final class PriceListExpiry
{
    public const BATCH = 200;

    /**
     * @return int lists marked as notified
     */
    public function notify(): int
    {
        $settings = app(B2bSettings::class);

        if (! $settings->contract_prices_enabled || $settings->contract_expiry_notice_days < 1) {
            return 0;
        }

        $today = ContractPrices::today();
        $until = CarbonImmutable::parse($today)->addDays($settings->contract_expiry_notice_days)->toDateString();
        $lists = PriceList::query()
            ->where('is_active', true)
            ->whereNull('expiry_notified_at')
            ->whereDate('valid_until', '>=', $today)
            ->whereDate('valid_until', '<=', $until)
            ->orderBy('id')
            ->limit(self::BATCH)
            ->get(['id', 'name', 'valid_until']);

        if ($lists->isEmpty()) {
            return 0;
        }

        $notifications = app(NotificationSettings::class);
        $telegram = $notifications->notify_shop_telegram && app(TelegramNotifier::class)->isEnabled();
        $emails = $notifications->notify_shop_email ? array_values(array_unique(array_filter($notifications->notify_emails))) : [];
        $notified = 0;

        foreach ($lists as $list) {
            $params = ['name' => $list->name, 'date' => $list->valid_until?->format('d.m.Y') ?? ''];
            /** @var list<ShouldQueue> $jobs */
            $jobs = [];

            foreach ($emails as $email) {
                $jobs[] = new SendPriceListNotice(SendPriceListNotice::MAIL, $email, $params);
            }

            if ($telegram) {
                $jobs[] = new SendPriceListNotice(SendPriceListNotice::TELEGRAM, null, $params);
            }

            // The mark and the jobs are one transaction, so a notice is neither lost nor sent twice.
            $notified += DB::transaction(function () use ($list, $jobs): int {
                $claimed = PriceList::query()->whereKey($list->id)->whereNull('expiry_notified_at')->toBase()->update(['expiry_notified_at' => now()]);

                if ($claimed === 1) {
                    JobFanOut::dispatch($jobs);
                }

                return $claimed;
            });
        }

        return $notified;
    }
}
