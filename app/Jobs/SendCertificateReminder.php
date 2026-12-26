<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\GiftCertificateStatus;
use App\Mail\CertificateExpiringMail;
use App\Models\GiftCertificate;
use App\Services\Certificates\CertificateFeatures;
use App\Services\Certificates\CertificateReminders;
use App\Services\Notifications\MailDeliveryException;
use App\Settings\LoyaltySettings;
use App\Support\Money;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * GC-25: the «срок истекает» letter of one certificate. The state is read again when the job runs.
 */
class SendCertificateReminder implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(public readonly int $certificateId)
    {
        $this->afterCommit();
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(CertificateFeatures $features, LoyaltySettings $settings): void
    {
        $certificate = GiftCertificate::query()->listed()->with('customer')->find($this->certificateId);

        if ($certificate === null || ! $features->enabled() || $certificate->status !== GiftCertificateStatus::Active
            || $certificate->hasExpired() || Money::fromRubles($certificate->balance) === 0
            // The term may have been moved, or the reminder switched off, since the job was queued.
            || $settings->certificate_expiry_reminder_days <= 0 || $certificate->expires_at === null
            || $certificate->expires_at->gt(CertificateReminders::windowEnd($settings->certificate_expiry_reminder_days))) {
            return;
        }

        $email = CertificateReminders::address($certificate);

        if ($email !== null) {
            Mail::to($email)->send(new CertificateExpiringMail($certificate));
        }
    }

    public function failed(Throwable $e): void
    {
        Log::warning('Certificate reminder failed', [
            'certificate_id' => $this->certificateId,
            'exception' => $e::class,
            'message' => MailDeliveryException::mask($e->getMessage()),
        ]);
    }
}
