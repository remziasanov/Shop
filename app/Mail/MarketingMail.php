<?php

declare(strict_types=1);

namespace App\Mail;

use App\Mail\Concerns\StripsMarkdownEscapes;
use App\Services\Marketing\MarketingContent;
use App\Services\Marketing\MarketingMailer;
use App\Services\Notifications\Templates\TemplateText;
use App\Settings\LegalSettings;
use App\Support\ShopName;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/**
 * An advertising letter (ML-09): the composer's content with the advertising mark, the legal footer, the refusal link
 * and the one-click refusal headers added by code.
 */
class MarketingMail extends Mailable
{
    use StripsMarkdownEscapes;

    public function __construct(
        public readonly MarketingContent $marketing,
        public readonly string $unsubscribeUrl,
        public readonly string $adLabel = '',
    ) {
        $this->stripMarkdownEscapesFromTextPart();
    }

    public function envelope(): Envelope
    {
        $mailer = app(MarketingMailer::class);
        $reply = $mailer->replyTo();

        return new Envelope(
            from: $mailer->from(),
            replyTo: $reply !== null ? [$reply] : [],
            subject: trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $this->marketing->subject)),
        );
    }

    public function headers(): Headers
    {
        return new Headers(text: [
            'List-Unsubscribe' => '<'.$this->unsubscribeUrl.'>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
            'Precedence' => 'bulk',
        ]);
    }

    /** ET-06: the text part shows the words, not the Markdown signs. */
    protected function buildMarkdownText($viewData)
    {
        $text = app(TemplateText::class);
        $viewData['body'] = $text->markdownToPlain($this->marketing->body);
        $viewData['outro'] = $this->marketing->outro === null ? null : $text->markdownToPlain($this->marketing->outro);

        return parent::buildMarkdownText($viewData);
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.marketing', with: [
            'marketing' => $this->marketing,
            // Belt and braces: composers give no raw HTML; a stray tag is shown as text.
            'body' => str_replace('<', '&lt;', $this->marketing->body),
            'outro' => $this->marketing->outro === null ? null : str_replace('<', '&lt;', $this->marketing->outro),
            'adLabel' => trim($this->adLabel),
            'unsubscribe' => $this->unsubscribeUrl,
            'shop' => ShopName::get(),
            'seller' => trim((string) app(LegalSettings::class)->seller_details),
        ]);
    }
}
