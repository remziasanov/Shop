<?php

declare(strict_types=1);

namespace App\Mail;

use App\Enums\MailTemplateKey;
use App\Mail\Concerns\StripsMarkdownEscapes;
use App\Mail\Concerns\UsesMailTemplate;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * LP-26, D-353: «баллы сгорают» — a service message about the account: no goods, offers or promo codes, a closed list
 * of variables.
 */
class PointsExpiringMail extends Mailable
{
    use StripsMarkdownEscapes;
    use UsesMailTemplate;

    public function __construct(
        public readonly int $balance,
        public readonly int $expiring,
        public readonly string $date,
    ) {
        $this->stripMarkdownEscapesFromTextPart();
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->templatedSubject(__('loyalty.reminder.title')));
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.points-expiring', with: [
            'values' => $this->templateValues(),
        ] + $this->templateBlocks());
    }

    protected function templateKey(): ?MailTemplateKey
    {
        return MailTemplateKey::PointsExpiring;
    }

    /**
     * @return array<string, string>
     */
    protected function templateValues(): array
    {
        return [
            'balance' => (string) $this->balance,
            'expiring' => (string) $this->expiring,
            'date' => $this->date,
            'account_url' => route('customer.bonuses'),
        ];
    }
}
