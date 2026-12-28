<?php

declare(strict_types=1);

namespace App\Mail;

use App\Enums\StaffSecurityNotice;
use App\Mail\Concerns\StripsMarkdownEscapes;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Service message about the staff account: what happened, when, what to do. No codes and no sign-in links (TF-16).
 */
class StaffSecurityNoticeMail extends Mailable
{
    use Queueable;
    use SerializesModels;
    use StripsMarkdownEscapes;

    /**
     * @param  array<string, string|null>  $details
     */
    public function __construct(public readonly StaffSecurityNotice $notice, public readonly array $details) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('security.mail.subject.'.$this->notice->value));
    }

    public function content(): Content
    {
        $this->stripMarkdownEscapesFromTextPart();

        return new Content(markdown: 'mail.staff-security', with: ['lines' => $this->lines()]);
    }

    /**
     * @return list<string>
     */
    public function lines(): array
    {
        $lines = [__('security.mail.body.'.$this->notice->value, ['at' => (string) ($this->details['at'] ?? '')])];

        if ($this->notice === StaffSecurityNotice::Reset) {
            $lines[] = ($this->details['by'] ?? null) === null
                ? __('security.mail.reset_console')
                : __('security.mail.reset_by', ['name' => (string) $this->details['by']]);
        }

        if ($this->notice === StaffSecurityNotice::NewDevice) {
            $lines[] = __('security.mail.device', ['device' => (string) ($this->details['device'] ?? '')]);

            if (($this->details['ip'] ?? null) !== null) {
                $lines[] = __('security.mail.ip', ['ip' => (string) $this->details['ip']]);
            }
        }

        $lines[] = __('security.mail.not_you');

        return $lines;
    }

    public function plainText(): string
    {
        return __('security.mail.subject.'.$this->notice->value)."\n\n".implode("\n", $this->lines());
    }
}
