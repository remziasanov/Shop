<?php

declare(strict_types=1);

namespace App\Mail;

use App\Enums\MailTemplateKey;
use App\Mail\Concerns\StripsMarkdownEscapes;
use App\Mail\Concerns\UsesMailTemplate;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Services\Returns\ReturnPresenter;
use App\Support\MarkdownEscaper;
use App\Support\Money;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * RT-19: a posted return: numbers, date, positions, the amount to pay back and «Как мы вернём деньги». Not a cash
 * receipt; the reason and the staff comment are never part of it.
 */
class OrderReturnCustomerMail extends Mailable
{
    use StripsMarkdownEscapes;
    use UsesMailTemplate;

    public function __construct(
        public readonly Order $order,
        public readonly OrderReturn $orderReturn,
        public readonly string $moneyText,
    ) {
        $this->stripMarkdownEscapesFromTextPart();
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->templatedSubject(__('returns.mail.subject', ['number' => $this->order->number])));
    }

    public function content(): Content
    {
        $lines = [];

        foreach ($this->orderReturn->items as $item) {
            $lines[] = __('returns.mail.item', [
                'name' => MarkdownEscaper::inline($item->titleText()),
                'qty' => $item->qty,
            ]);
        }

        return new Content(markdown: 'mail.order-return', with: [
            'order' => $this->order,
            'returnNumber' => $this->orderReturn->number,
            'date' => (string) $this->orderReturn->posted_at?->format('d.m.Y'),
            'lines' => $lines,
            'amount' => Money::format(Money::fromRubles($this->orderReturn->refund_amount)),
            'moneyText' => $this->moneyText,
            'splitLines' => ReturnPresenter::tenderLines($this->order, $this->orderReturn),
        ] + $this->templateBlocks());
    }

    protected function templateKey(): ?MailTemplateKey
    {
        return MailTemplateKey::OrderReturn;
    }

    /**
     * @return array<string, string>
     */
    protected function templateValues(): array
    {
        return [
            'order_number' => $this->order->number,
            'customer_name' => $this->order->customer_name,
            'return_number' => $this->orderReturn->number,
            'amount' => Money::format(Money::fromRubles($this->orderReturn->refund_amount)),
        ];
    }
}
