<?php

declare(strict_types=1);

namespace App\Mail;

use App\Mail\Concerns\StripsMarkdownEscapes;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** CO-11: the service letter to a manager about a buyer's order for the company. */
class CompanyOrderMail extends Mailable
{
    use StripsMarkdownEscapes;

    public function __construct(
        public readonly string $number,
        public readonly string $companyName,
        public readonly string $buyerName,
        public readonly string $total,
        public readonly string $orderUrl,
    ) {
        $this->stripMarkdownEscapesFromTextPart();
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('b2b.companies.mail.order_subject', ['number' => $this->number]));
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.company-order');
    }
}
