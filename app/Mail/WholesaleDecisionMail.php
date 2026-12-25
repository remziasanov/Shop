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
 * Sent to the customer when the wholesale application is decided (CG-23): the group and what became available, or the
 * reason and how to apply again. Queued (database queue, three attempts).
 */
class WholesaleDecisionMail extends Mailable implements ShouldQueue
{
    use Queueable;
    use SerializesModels;
    use StripsMarkdownEscapes;
    use UsesMailTemplate;

    public int $tries = 3;

    /** Every queued job finishes within 40 s (TZ section 2); without it the worker default of 60 s would apply. */
    public int $timeout = 30;

    /**
     * @param  list<string>  $available  what the granted group offers (approved only)
     */
    public function __construct(
        public readonly string $name,
        public readonly bool $approved,
        public readonly ?string $groupName,
        public readonly array $available,
        public readonly ?string $reason,
        public readonly string $url,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->templatedSubject($this->approved ? __('wholesale.mail.approved_subject') : __('wholesale.mail.rejected_subject')));
    }

    public function content(): Content
    {
        $this->stripMarkdownEscapesFromTextPart();

        return new Content(markdown: 'mail.wholesale-decision', with: [
            'name' => $this->name,
            'approved' => $this->approved,
            'groupName' => $this->groupName,
            'available' => $this->available,
            'reason' => $this->reason,
            'url' => $this->url,
        ] + $this->templateBlocks());
    }

    protected function templateKey(): ?MailTemplateKey
    {
        return $this->approved ? MailTemplateKey::WholesaleApproved : MailTemplateKey::WholesaleRejected;
    }

    /**
     * @return array<string, string>
     */
    protected function templateValues(): array
    {
        return [
            'customer_name' => $this->name,
            'group_name' => (string) $this->groupName,
            'reason' => (string) $this->reason,
        ];
    }
}
