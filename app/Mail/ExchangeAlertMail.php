<?php

declare(strict_types=1);

namespace App\Mail;

use App\Mail\Concerns\StripsMarkdownEscapes;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * IX-09: a notice about the exchange. Sent by SendExchangeAlert (the queued part).
 */
class ExchangeAlertMail extends Mailable
{
    use StripsMarkdownEscapes;

    public function __construct(public readonly string $subjectLine, public readonly string $body)
    {
        $this->stripMarkdownEscapesFromTextPart();
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine);
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.phone-verification-alert', with: ['title' => $this->subjectLine, 'body' => $this->body]);
    }
}
