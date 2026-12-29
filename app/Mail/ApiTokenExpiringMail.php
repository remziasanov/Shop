<?php

declare(strict_types=1);

namespace App\Mail;

use App\Mail\Concerns\StripsMarkdownEscapes;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * API-02: the notice about an API token that expires soon. Sent by SendApiTokenNotice (the queued part).
 */
class ApiTokenExpiringMail extends Mailable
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
