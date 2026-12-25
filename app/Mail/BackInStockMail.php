<?php

declare(strict_types=1);

namespace App\Mail;

use App\Enums\MailTemplateKey;
use App\Mail\Concerns\StripsMarkdownEscapes;
use App\Mail\Concerns\UsesMailTemplate;
use App\Models\StockSubscription;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * BS-07: one product is back in stock. Sent once per request, not an advertisement: nothing else is in it.
 */
class BackInStockMail extends Mailable implements ShouldQueue
{
    use Queueable;
    use SerializesModels;
    use StripsMarkdownEscapes;
    use UsesMailTemplate;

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
        return new Envelope(subject: $this->templatedSubject(__('back_in_stock.message.subject', ['name' => $this->productName])));
    }

    public function content(): Content
    {
        $this->stripMarkdownEscapesFromTextPart();

        return new Content(markdown: 'mail.back-in-stock', with: [
            'productName' => $this->productName,
            'variantLabel' => $this->variantLabel,
            'url' => $this->url,
            'price' => $this->price,
        ] + $this->templateBlocks());
    }

    protected function templateKey(): ?MailTemplateKey
    {
        return MailTemplateKey::BackInStock;
    }

    /**
     * @return array<string, string>
     */
    protected function templateValues(): array
    {
        return [
            'product_name' => $this->productName,
            'variant' => (string) $this->variantLabel,
            'price' => (string) $this->price,
        ];
    }
}
