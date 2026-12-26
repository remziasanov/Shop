<?php

declare(strict_types=1);

namespace App\Mail;

use App\Enums\MailTemplateKey;
use App\Mail\Concerns\StripsMarkdownEscapes;
use App\Mail\Concerns\UsesMailTemplate;
use App\Models\GiftCertificate;
use App\Services\Certificates\CertificateFeatures;
use App\Support\Money;
use Illuminate\Mail\Attachment;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * GC-31: the certificate for its recipient, with the PDF. A service letter (SB-02): no offers. Never queued — the code
 * is a property of the object.
 */
class GiftCertificateMail extends Mailable
{
    use StripsMarkdownEscapes;
    use UsesMailTemplate;

    public function __construct(
        public readonly GiftCertificate $certificate,
        #[\SensitiveParameter] public readonly string $code,
        private readonly ?string $pdf = null,
    ) {
        $this->stripMarkdownEscapesFromTextPart();
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->templatedSubject(__('certificates.mail.subject')));
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.gift-certificate', with: [
            'name' => (string) $this->certificate->recipient_name,
            'amount' => Money::format(Money::fromRubles($this->certificate->initial_amount)),
            'formattedCode' => $this->code,
            'expires' => $this->certificate->expires_at?->format('d.m.Y'),
            'wish' => (string) $this->certificate->message,
            'checkUrl' => app(CertificateFeatures::class)->balancePage() ? url('/gift-card') : null,
        ] + $this->templateBlocks());
    }

    /**
     * @return list<Attachment>
     */
    public function attachments(): array
    {
        return $this->pdf === null ? [] : [Attachment::fromData(fn (): string => (string) $this->pdf, 'certificate.pdf')->withMime('application/pdf')];
    }

    protected function templateKey(): ?MailTemplateKey
    {
        return MailTemplateKey::GiftCertificate;
    }

    /**
     * @return array<string, string>
     */
    protected function templateValues(): array
    {
        return [
            'recipient_name' => (string) $this->certificate->recipient_name,
            'amount' => Money::format(Money::fromRubles($this->certificate->initial_amount)),
            'code' => $this->code,
            'expires' => $this->certificate->expires_at?->format('d.m.Y') ?? __('certificates.mail.no_expiry'),
            'check_url' => app(CertificateFeatures::class)->balancePage() ? url('/gift-card') : '',
        ];
    }
}
