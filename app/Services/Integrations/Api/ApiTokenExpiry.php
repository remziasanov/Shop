<?php

declare(strict_types=1);

namespace App\Services\Integrations\Api;

use App\Jobs\SendApiTokenNotice;
use App\Models\ApiToken;
use App\Services\Notifications\JobFanOut;
use App\Services\Notifications\TelegramNotifier;
use App\Settings\NotificationSettings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;

/**
 * API-02, NF-175: one notice to the shop 14 days before a token expires, a step of `shop:b2b`. Only queues jobs, in
 * batches; no query while the API was never switched on.
 */
final class ApiTokenExpiry
{
    public const DAYS_BEFORE = 14;

    public const BATCH = 200;

    public function __construct(private readonly ApiFeatures $features) {}

    /**
     * @return int tokens marked as notified
     */
    public function notify(): int
    {
        if (! $this->features->seen()) {
            return 0;
        }

        $tokens = ApiToken::query()
            ->whereNull('revoked_at')
            ->whereNull('expiry_notified_at')
            ->where('expires_at', '>', now())
            ->where('expires_at', '<=', now()->addDays(self::DAYS_BEFORE))
            ->orderBy('id')
            ->limit(self::BATCH)
            ->get(['id', 'name', 'token_prefix', 'expires_at']);

        $settings = app(NotificationSettings::class);
        $telegram = $settings->notify_shop_telegram && app(TelegramNotifier::class)->isEnabled();
        $emails = $settings->notify_shop_email ? array_values(array_unique(array_filter($settings->notify_emails))) : [];
        $notified = 0;

        foreach ($tokens as $token) {
            $params = ['name' => $token->name, 'prefix' => $token->token_prefix, 'date' => $token->expires_at?->format('d.m.Y') ?? ''];
            /** @var list<ShouldQueue> $jobs */
            $jobs = [];

            foreach ($emails as $email) {
                $jobs[] = new SendApiTokenNotice(SendApiTokenNotice::MAIL, $email, $params);
            }

            if ($telegram) {
                $jobs[] = new SendApiTokenNotice(SendApiTokenNotice::TELEGRAM, null, $params);
            }

            // The mark and the jobs are one transaction, so a notice is neither lost nor sent twice.
            $notified += DB::transaction(function () use ($token, $jobs): int {
                $claimed = ApiToken::query()->whereKey($token->id)->whereNull('expiry_notified_at')->toBase()->update(['expiry_notified_at' => now()]);

                if ($claimed === 1) {
                    JobFanOut::dispatch($jobs);
                }

                return $claimed;
            });
        }

        return $notified;
    }
}
