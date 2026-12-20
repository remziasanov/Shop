<?php

declare(strict_types=1);

namespace App\Mail;

use App\Enums\VerificationPurpose;
use App\Mail\Concerns\StripsMarkdownEscapes;
use App\Settings\CustomerSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The mail with a one-time code (CA-25): confirm the address, sign in, reset the password, change the e-mail, delete
 * the account. The code and the validity are in the subject and the text. Queued (database queue, three attempts) and
 * encrypted in the queue payload, so a plain code never sits in the `jobs` / `failed_jobs` tables.
 */
class CustomerCodeMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;
    use SerializesModels;
    use StripsMarkdownEscapes;

    public int $tries = 3;

    /** Every queued job finishes within 40 s (TZ section 2); without it the worker default of 60 s would apply. */
    public int $timeout = 30;

    public function __construct(
        public readonly VerificationPurpose $purpose,
        public readonly string $code,
        public readonly int $ttlMinutes,
        public readonly ?string $name = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('account.mail.code_subject.'.$this->purpose->value, ['code' => $this->code]));
    }

    public function content(): Content
    {
        $this->stripMarkdownEscapesFromTextPart();

        $settings = app(CustomerSettings::class);

        return new Content(markdown: 'mail.customer-code', with: [
            'purpose' => $this->purpose,
            'code' => $this->code,
            'ttlMinutes' => $this->ttlMinutes,
            'name' => $this->name,
            'warning' => $settings->code_mail_warning,
            'footer' => $settings->code_mail_footer,
        ]);
    }
}
