<?php

declare(strict_types=1);

namespace App\Services\Notifications\Messages;

use App\Enums\ReviewFlag;
use App\Filament\Resources\Reviews\ReviewResource;
use App\Models\Review;
use App\Services\Notifications\HtmlEscaper;
use Illuminate\Support\Str;

/**
 * RV-24: «Новый отзыв» of the work chat (`parse_mode=HTML`), without the name or contacts of the author.
 */
final class ReviewMessage
{
    public function render(Review $review): string
    {
        $lines = [
            '<b>'.HtmlEscaper::e(__('reviews.staff.title')).'</b>',
            HtmlEscaper::e($review->product->name),
            HtmlEscaper::e(__('reviews.rating_of', ['rating' => $review->rating])),
        ];

        if (filled($review->body)) {
            $lines[] = '';
            $lines[] = HtmlEscaper::e(Str::limit((string) $review->body, 300));
        }

        if (($review->flags ?? []) !== []) {
            $lines[] = HtmlEscaper::e(__('reviews.staff.flags', ['flags' => implode(', ', array_map(
                fn (string $flag): string => ReviewFlag::from($flag)->label(), $review->flags,
            ))]));
        }

        $lines[] = '';
        $lines[] = '<a href="'.HtmlEscaper::e(ReviewResource::getUrl('view', ['record' => $review], panel: 'admin')).'">'.HtmlEscaper::e(__('reviews.staff.open')).'</a>';

        return implode("\n", $lines);
    }
}
