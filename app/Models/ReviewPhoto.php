<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\ReviewPhotoFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A photo of a review (RV-07). Written by the upload service only.
 *
 * @property int $id
 * @property int $review_id
 * @property string $path on the `public` disk
 * @property string $thumb_path
 * @property int $width
 * @property int $height
 * @property int $sort
 */
class ReviewPhoto extends Model
{
    /** @use HasFactory<ReviewPhotoFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $fillable = ['review_id', 'path', 'thumb_path', 'width', 'height', 'sort'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['review_id' => 'integer', 'width' => 'integer', 'height' => 'integer', 'sort' => 'integer'];
    }

    /**
     * @return BelongsTo<Review, $this>
     */
    public function review(): BelongsTo
    {
        return $this->belongsTo(Review::class);
    }
}
