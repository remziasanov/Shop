<?php

declare(strict_types=1);

namespace App\Mail;

use App\Mail\Concerns\StripsMarkdownEscapes;
use App\Models\Review;
use App\Services\Reviews\ReviewNotifications;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * RV-25: to the author — the review was published, rejected or hidden, or the shop replied. The payload holds the
 * review id only.
 */
class ReviewAuthorMail extends Mailable implements ShouldQueue
{
    use Queueable;
    use SerializesModels;
    use StripsMarkdownEscapes;

    public int $tries = 3;

    public int $timeout = 30;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public readonly int $reviewId, public readonly string $event) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('reviews.notify.'.$this->event.'.title'));
    }

    public function content(): Content
    {
        $this->stripMarkdownEscapesFromTextPart();
        $review = Review::query()->with('product')->find($this->reviewId);

        return new Content(markdown: 'mail.review-author', with: [
            'product' => (string) $review?->product->name,
            'event' => $this->event,
            'reason' => $this->event === ReviewNotifications::REJECTED ? $review?->reject_reason : null,
            'comment' => $this->event === ReviewNotifications::REJECTED ? $review?->reject_comment : null,
            'reply' => $this->event === ReviewNotifications::REPLY ? $review?->reply : null,
            'url' => $review !== null && $this->event !== ReviewNotifications::REJECTED
                ? route('product.show', $review->product->slug).'#reviews' : null,
        ]);
    }
}
