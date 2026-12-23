<?php

declare(strict_types=1);

namespace App\Mail;

use App\Mail\Concerns\StripsMarkdownEscapes;
use App\Models\Order;
use App\Support\Money;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * A payment mark or a refund of a request (PS-07). Amounts are kopecks as they were after the operation. The text says
 * that it is not a cash receipt (NF-87).
 */
class OrderPaymentCustomerMail extends Mailable
{
    use StripsMarkdownEscapes;

    public function __construct(
        public readonly Order $order,
        public readonly bool $refund,
        public readonly int $amount,
        public readonly int $paid,
        public readonly int $total,
    ) {
        $this->stripMarkdownEscapesFromTextPart();
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __($this->refund ? 'payments.mail.refund_subject' : 'payments.mail.paid_subject', [
            'number' => $this->order->number,
        ]));
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.order-payment', with: [
            'order' => $this->order,
            'refund' => $this->refund,
            'amountText' => Money::format($this->amount),
            'paidText' => Money::format($this->paid),
            'totalText' => Money::format($this->total),
            'remaining' => Money::format(max(0, $this->total - $this->paid)),
            'hasRemainder' => $this->total > $this->paid,
        ]);
    }
}
