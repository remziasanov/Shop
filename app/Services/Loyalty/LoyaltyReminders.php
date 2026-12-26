<?php

declare(strict_types=1);

namespace App\Services\Loyalty;

use App\Jobs\SendPointsExpiryReminder;
use App\Services\Certificates\LoyaltyState;
use App\Settings\LoyaltySettings;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * LP-26, D-353: «баллы сгорают» once a day after 10:00, at most 50 a run and once in 30 days a customer. A service
 * message about the account. Nothing, not even a query, while points or the reminder are off.
 */
final class LoyaltyReminders
{
    public const BATCH = 50;

    public const HOUR = 10;

    public const PAUSE_DAYS = 30;

    public function __construct(
        private readonly LoyaltyFeatures $features,
        private readonly LoyaltySettings $settings,
        private readonly LoyaltyLedger $ledger,
        private readonly LoyaltyState $state,
    ) {}

    public function run(): int
    {
        if (! $this->features->enabled() || ! $this->features->used() || ! $this->settings->points_expiry_reminder
            || now()->hour < self::HOUR || $this->settings->points_reminded_on === now()->toDateString()) {
            return 0;
        }

        // In the settings, not the cache: a cleared cache must not repeat the day's run.
        $this->state->write(['points_reminded_on' => now()->toDateString()]);

        $ids = DB::table('loyalty_lots as l')
            ->join('loyalty_accounts as a', 'a.customer_id', '=', 'l.customer_id')
            ->join('customers as c', 'c.id', '=', 'l.customer_id')
            ->whereNull('l.closed_at')
            ->where('l.expires_at', '>', now())
            ->where('l.expires_at', '<=', self::windowEnd($this->settings->points_expiry_reminder_days))
            ->where('c.loyalty_notices', true)->where('c.is_blocked', false)->whereNull('c.anonymized_at')
            ->where(fn ($query) => $query->whereNull('a.expiry_notified_at')->orWhere('a.expiry_notified_at', '<', now()->subDays(self::PAUSE_DAYS)))
            ->groupBy('l.customer_id')
            ->havingRaw('sum(l.remaining) >= ?', [max(1, $this->settings->points_reminder_min)])
            ->orderBy('l.customer_id')
            ->limit(self::BATCH)
            ->pluck('l.customer_id')->map(fn (mixed $id): int => (int) $id)->all();

        foreach ($ids as $id) {
            $this->ledger->markReminded($id);
            SendPointsExpiryReminder::dispatch($id);
        }

        return count($ids);
    }

    /** The last term the reminder is about. */
    public static function windowEnd(int $days): CarbonInterface
    {
        return now()->addDays($days)->endOfDay();
    }

    /** Whether what burns within the window still reaches the threshold; asked again by the job before it sends. */
    public function stillDue(int $customerId): bool
    {
        $expiring = (int) DB::table('loyalty_lots')->where('customer_id', $customerId)->whereNull('closed_at')
            ->where('expires_at', '>', now())
            ->where('expires_at', '<=', self::windowEnd($this->settings->points_expiry_reminder_days))
            ->sum('remaining');

        return $expiring >= max(1, $this->settings->points_reminder_min);
    }
}
