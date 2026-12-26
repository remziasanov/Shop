<?php

declare(strict_types=1);

namespace App\Services\Certificates;

use App\Enums\GiftCertificateStatus;
use App\Jobs\SendCertificateReminder;
use App\Models\GiftCertificate;
use App\Settings\LoyaltySettings;
use Illuminate\Contracts\Cache\Repository;

/**
 * GC-25, NF-150: one reminder per certificate, queued once a day after 10:00, at most 50 a run. Nothing, not even a
 * query, while the feature is off, was never used or the reminder is switched off.
 */
final class CertificateReminders
{
    public const BATCH = 50;

    public const HOUR = 10;

    public const DAY_KEY = 'loyalty.certificates.reminded';

    public function __construct(
        private readonly CertificateFeatures $features,
        private readonly LoyaltySettings $settings,
        private readonly Repository $cache,
    ) {}

    public function run(): int
    {
        $days = $this->settings->certificate_expiry_reminder_days;

        if ($days <= 0 || ! $this->features->enabled() || ! $this->features->used()
            || now()->hour < self::HOUR || $this->cache->get(self::DAY_KEY) === now()->toDateString()) {
            return 0;
        }

        $this->cache->put(self::DAY_KEY, now()->toDateString(), now()->endOfDay());

        $ids = GiftCertificate::query()
            ->where('status', GiftCertificateStatus::Active->value)
            ->where('balance', '>', 0)
            ->whereNull('expiry_notified_at')
            ->where('expires_at', '>', now())
            ->where('expires_at', '<=', now()->addDays($days)->endOfDay())
            ->where(fn ($query) => $query->whereNotNull('recipient_email')->orWhereNotNull('customer_id'))
            ->orderBy('expires_at')
            ->orderBy('id')
            ->limit(self::BATCH)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        foreach ($ids as $id) {
            GiftCertificate::query()->whereKey($id)->toBase()->update(['expiry_notified_at' => now()]);
            SendCertificateReminder::dispatch($id);
        }

        return count($ids);
    }

    /** The recipient of the certificate, else the customer it is bound to; null without an address. */
    public static function address(GiftCertificate $certificate): ?string
    {
        $email = filled($certificate->recipient_email) ? $certificate->recipient_email : $certificate->customer?->email;

        return filled($email) ? (string) $email : null;
    }
}
