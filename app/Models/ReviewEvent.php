<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ReviewAction;
use Carbon\CarbonInterface;
use Database\Factories\ReviewEventFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A row of the moderation journal of a review (RV-13), without the review text.
 *
 * @property int $id
 * @property int $review_id
 * @property int|null $user_id
 * @property ReviewAction $action
 * @property string|null $reason
 * @property CarbonInterface|null $created_at
 */
class ReviewEvent extends Model
{
    /** @use HasFactory<ReviewEventFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = ['review_id', 'user_id', 'action', 'reason'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['review_id' => 'integer', 'user_id' => 'integer', 'action' => ReviewAction::class];
    }

    /**
     * @return BelongsTo<Review, $this>
     */
    public function review(): BelongsTo
    {
        return $this->belongsTo(Review::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
