<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\GiftCertificateStatus;
use App\Mail\GiftCertificateMail;
use App\Models\GiftCertificate;
use App\Services\Certificates\CertificateCode;
use App\Services\Certificates\CertificateFeatures;
use App\Services\Certificates\CertificatePdf;
use App\Services\Notifications\MailDeliveryException;
use App\Services\Notifications\ScrubbedException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * GC-31: one certificate letter with its PDF. The job holds the id only: the code is read and decrypted here, and no
 * error keeps it (the message of a failure is replaced).
 */
class SendGiftCertificate implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 40;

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

    public function handle(CertificateFeatures $features, CertificateCode $codes, CertificatePdf $pdf): void
    {
        $certificate = GiftCertificate::query()->listed()->find($this->certificateId);

        // The address recorded when «Отправить» was pressed (what the card shows), not one typed since.
        if ($certificate === null || ! $features->enabled() || blank($certificate->sent_email)
            || ! in_array($certificate->status, [GiftCertificateStatus::Active, GiftCertificateStatus::Used], true)) {
            return;
        }

        try {
            $code = $codes->decrypt($certificate);
            $mail = new GiftCertificateMail($certificate, $codes->format($code), $pdf->render([['certificate' => $certificate, 'code' => $code]]));
        } catch (Throwable $e) {
            // Building the letter and the PDF may quote their data, and with it the code: only the class goes on.
            throw new ScrubbedException($e::class);
        }

        // A mail server never quotes the letter back; its addresses are masked like those of every other letter.
        Mail::to((string) $certificate->sent_email)->send($mail);
    }

    public function failed(Throwable $e): void
    {
        Log::warning('Certificate email failed', [
            'certificate_id' => $this->certificateId,
            'exception' => MailDeliveryException::mask($e->getMessage()),
        ]);
    }
}
