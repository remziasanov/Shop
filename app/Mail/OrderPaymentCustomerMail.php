<?php

declare(strict_types=1);

namespace App\Mail;

use App\Enums\MailTemplateKey;
use App\Mail\Concerns\StripsMarkdownEscapes;
use App\Mail\Concerns\UsesMailTemplate;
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
    use UsesMailTemplate;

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
        return new Envelope(subject: $this->templatedSubject(__($this->refund ? 'payments.mail.refund_subject' : 'payments.mail.paid_subject', [
            'number' => $this->order->number,
        ])));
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
        ] + $this->templateBlocks());
    }

    protected function templateKey(): ?MailTemplateKey
    {
        return $this->refund ? MailTemplateKey::PaymentRefunded : MailTemplateKey::PaymentReceived;
    }

    /**
     * @return array<string, string>
     */
    protected function templateValues(): array
    {
        return [
            'order_number' => $this->order->number,
            'customer_name' => $this->order->customer_name,
            'amount' => Money::format($this->amount),
            'total' => Money::format($this->total),
        ];
    }
}
