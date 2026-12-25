<?php

declare(strict_types=1);

namespace App\Mail;

use App\Enums\MailTemplateKey;
use App\Mail\Concerns\StripsMarkdownEscapes;
use App\Mail\Concerns\UsesMailTemplate;
use App\Models\Order;
use App\Services\Orders\TrackingLink;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * «Трек-номер отправления» (TR-06): the service, the number and the link.
 */
class OrderTrackingCustomerMail extends Mailable
{
    use StripsMarkdownEscapes;
    use UsesMailTemplate;

    public function __construct(public readonly Order $order)
    {
        $this->stripMarkdownEscapesFromTextPart();
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->templatedSubject(__('order_desk.tracking.mail.subject', ['number' => $this->order->number])));
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.order-tracking', with: [
            'order' => $this->order,
            'tracking' => app(TrackingLink::class)->block($this->order),
        ] + $this->templateBlocks());
    }

    protected function templateKey(): ?MailTemplateKey
    {
        return MailTemplateKey::Tracking;
    }

    /**
     * @return array<string, string>
     */
    protected function templateValues(): array
    {
        $block = app(TrackingLink::class)->block($this->order);

        return [
            'order_number' => $this->order->number,
            'customer_name' => $this->order->customer_name,
            'carrier' => (string) ($block['carrier'] ?? ''),
            'tracking_number' => (string) ($block['number'] ?? $this->order->tracking_number),
        ];
    }
}
