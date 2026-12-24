<?php

declare(strict_types=1);

namespace App\Mail;

use App\Filament\Resources\Reviews\ReviewResource;
use App\Mail\Concerns\StripsMarkdownEscapes;
use App\Models\Review;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Str;

/**
 * RV-24: «Новый отзыв» to the shop: product, rating, the beginning of the text, the flags and a link to the admin.
 * No name, e-mail or phone of the author.
 */
class NewReviewShopMail extends Mailable
{
    use StripsMarkdownEscapes;

    public function __construct(public readonly Review $review)
    {
        $this->stripMarkdownEscapesFromTextPart();
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('reviews.staff.subject', ['rating' => $this->review->rating]));
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.review-shop', with: [
            'review' => $this->review->loadMissing('product'),
            'text' => Str::limit((string) $this->review->body, 300),
            'url' => ReviewResource::getUrl('view', ['record' => $this->review], panel: 'admin'),
        ]);
    }
}
