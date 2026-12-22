<?php

declare(strict_types=1);

namespace App\Mail;

use App\Mail\Concerns\StripsMarkdownEscapes;
use App\Models\StockSubscription;
use App\Services\Notifications\MailDeliveryException;
use App\Support\PiiMask;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Mail\Factory;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\SentMessage;
use Illuminate\Queue\SerializesModels;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Throwable;

/**
 * BS-07: one product is back in stock. Sent once per request, not an advertisement: nothing else is in it.
 */
class BackInStockMail extends Mailable implements ShouldQueue
{
    use Queueable;
    use SerializesModels;
    use StripsMarkdownEscapes;

    public int $tries = 3;

    /** Every queued job finishes within 40 s (TZ section 2). */
    public int $timeout = 30;

    public function __construct(
        public readonly string $productName,
        public readonly ?string $variantLabel,
        public readonly string $url,
        public readonly ?string $price,
        public readonly ?string $requestKey = null,
    ) {}

    /**
     * The transport quotes the recipient in its errors: the address is masked before the error reaches the log or
     * `failed_jobs` (NF-15).
     *
     * @param  Factory|Mailer  $mailer
     */
    public function send($mailer): ?SentMessage
    {
        try {
            return parent::send($mailer);
        } catch (TransportExceptionInterface|RfcComplianceException $e) {
            throw new MailDeliveryException(PiiMask::scrubEmails($e::class.': '.$e->getMessage()));
        }
    }

    /** The last attempt failed: the request stays closed and is shown as not delivered. */
    public function failed(Throwable $e): void
    {
        $subscription = $this->requestKey !== null ? StockSubscription::findByMessageKey($this->requestKey) : null;

        if ($subscription !== null) {
            StockSubscription::markUndelivered($subscription->id);
        }
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('back_in_stock.message.subject', ['name' => $this->productName]));
    }

    public function content(): Content
    {
        $this->stripMarkdownEscapesFromTextPart();

        return new Content(markdown: 'mail.back-in-stock', with: [
            'productName' => $this->productName,
            'variantLabel' => $this->variantLabel,
            'url' => $this->url,
            'price' => $this->price,
        ]);
    }
}
