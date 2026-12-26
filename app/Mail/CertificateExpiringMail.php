<?php

declare(strict_types=1);

namespace App\Mail;

use App\Enums\MailTemplateKey;
use App\Mail\Concerns\StripsMarkdownEscapes;
use App\Mail\Concerns\UsesMailTemplate;
use App\Models\GiftCertificate;
use App\Services\Certificates\CertificateFeatures;
use App\Support\Money;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * GC-25: «Срок действия сертификата ••••7KQ2 истекает» — a service letter with the last four characters only.
 */
class CertificateExpiringMail extends Mailable
{
    use StripsMarkdownEscapes;
    use UsesMailTemplate;

    public function __construct(public readonly GiftCertificate $certificate)
    {
        $this->stripMarkdownEscapesFromTextPart();
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->templatedSubject(__('certificates.mail.expiring_subject', $this->templateValues())));
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.certificate-expiring', with: [
            'values' => $this->templateValues(),
            'checkUrl' => app(CertificateFeatures::class)->balancePage() ? url('/gift-card') : null,
        ] + $this->templateBlocks());
    }

    protected function templateKey(): ?MailTemplateKey
    {
        return MailTemplateKey::CertificateExpiring;
    }

    /**
     * @return array<string, string>
     */
    protected function templateValues(): array
    {
        return [
            'code_tail' => $this->certificate->maskedCode(),
            'balance' => Money::format(Money::fromRubles($this->certificate->balance)),
            'expires' => $this->certificate->expires_at?->format('d.m.Y') ?? '',
            'check_url' => app(CertificateFeatures::class)->balancePage() ? url('/gift-card') : '',
        ];
    }
}
