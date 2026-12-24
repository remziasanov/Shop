<?php

declare(strict_types=1);

namespace App\Mail;

use App\Mail\Concerns\StripsMarkdownEscapes;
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

    public function __construct(public readonly Order $order)
    {
        $this->stripMarkdownEscapesFromTextPart();
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('order_desk.tracking.mail.subject', ['number' => $this->order->number]));
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.order-tracking', with: [
            'order' => $this->order,
            'tracking' => app(TrackingLink::class)->block($this->order),
        ]);
    }
}
