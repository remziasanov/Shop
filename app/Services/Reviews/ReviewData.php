<?php

declare(strict_types=1);

namespace App\Services\Reviews;

use Illuminate\Http\UploadedFile;

/**
 * What an author may send (RV-08): the rating, the text, photos and, on an edit, the photos to remove.
 */
final readonly class ReviewData
{
    /**
     * @param  list<UploadedFile>  $photos
     * @param  list<int>  $removePhotos  ids of photos of the edited review
     */
    public function __construct(
        public int $rating,
        public ?string $body,
        public array $photos = [],
        public array $removePhotos = [],
    ) {}
}
