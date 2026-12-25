<?php

declare(strict_types=1);

namespace App\Mail;

use App\Services\Marketing\MarketingMailer;
use App\Support\ShopName;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The test letter of the marketing box (ML-08), to a staff member.
 */
class MarketingTestMail extends Mailable
{
    public function envelope(): Envelope
    {
        $mailer = app(MarketingMailer::class);

        return new Envelope(from: $mailer->from(), subject: __('reengagement.mailbox.test_subject'));
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.test', with: ['shopName' => ShopName::get()]);
    }
}
