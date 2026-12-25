<?php

declare(strict_types=1);

namespace App\Mail;

use App\Enums\MailTemplateKey;
use App\Mail\Concerns\StripsMarkdownEscapes;
use App\Mail\Concerns\UsesMailTemplate;
use App\Models\Order;
use App\Services\Reviews\ReviewLinks;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/**
 * RV-26: «rate your purchase»: up to five products with a button each, the order number and the refusal link. A service
 * message about a completed order: no prices, discounts or promo codes.
 */
class ReviewRequestMail extends Mailable
{
    use StripsMarkdownEscapes;
    use UsesMailTemplate;

    /**
     * @param  list<array{name: string, url: string, image: string|null}>  $links
     */
    public function __construct(public readonly Order $order, public readonly array $links)
    {
        $this->stripMarkdownEscapesFromTextPart();
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->templatedSubject(__('reviews.request.title', ['number' => $this->order->number])));
    }

    /** RFC 8058: mail clients offer their own «unsubscribe» and post to the signed address. */
    public function headers(): Headers
    {
        return new Headers(text: [
            'List-Unsubscribe' => '<'.ReviewLinks::unsubscribe($this->order).'>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ]);
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.review-request', with: [
            'order' => $this->order,
            'links' => $this->links,
            'unsubscribe' => ReviewLinks::unsubscribe($this->order),
        ] + $this->templateBlocks());
    }

    protected function templateKey(): ?MailTemplateKey
    {
        return MailTemplateKey::ReviewRequest;
    }

    /**
     * @return array<string, string>
     */
    protected function templateValues(): array
    {
        return [
            'order_number' => $this->order->number,
            'customer_name' => $this->order->customer_name,
        ];
    }
}
