<?php

declare(strict_types=1);

namespace App\Mail;

use App\Mail\Concerns\StripsMarkdownEscapes;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * AR-04: the letter of a rule to staff or to the notification addresses of the shop.
 */
class AutomationNoticeMail extends Mailable
{
    use StripsMarkdownEscapes;

    /**
     * @param  list<string>  $lines
     */
    public function __construct(public readonly string $heading, public readonly array $lines, public readonly ?string $url)
    {
        $this->stripMarkdownEscapesFromTextPart();
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->heading);
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.automation-notice', with: ['heading' => $this->heading, 'lines' => $this->lines, 'url' => $this->url]);
    }
}
