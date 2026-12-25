<?php

declare(strict_types=1);

namespace App\Mail;

use App\Enums\MailTemplateKey;
use App\Mail\Concerns\StripsMarkdownEscapes;
use App\Mail\Concerns\UsesMailTemplate;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Sent when a background export of the order history is ready (CX-06, optional by the setting): the link works for the
 * signed-in owner of the file only. Queued (database queue, three attempts).
 */
class CustomerExportReadyMail extends Mailable implements ShouldQueue
{
    use Queueable;
    use SerializesModels;
    use StripsMarkdownEscapes;
    use UsesMailTemplate;

    public int $tries = 3;

    /** Every queued job finishes within 40 s (TZ section 2); without it the worker default of 60 s would apply. */
    public int $timeout = 30;

    public function __construct(
        public readonly string $name,
        public readonly string $format,
        public readonly string $url,
        public readonly string $until,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->templatedSubject(__('customer_export.mail.subject')));
    }

    public function content(): Content
    {
        $this->stripMarkdownEscapesFromTextPart();

        return new Content(markdown: 'mail.customer-export-ready', with: [
            'name' => $this->name,
            'format' => $this->format,
            'url' => $this->url,
            'until' => $this->until,
        ] + $this->templateBlocks());
    }

    protected function templateKey(): ?MailTemplateKey
    {
        return MailTemplateKey::ExportReady;
    }

    /**
     * @return array<string, string>
     */
    protected function templateValues(): array
    {
        return [
            'customer_name' => $this->name,
            'format' => $this->format,
            'until' => $this->until,
        ];
    }
}
