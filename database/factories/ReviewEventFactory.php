<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ReviewAction;
use App\Models\Review;
use App\Models\ReviewEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewEvent>
 */
class ReviewEventFactory extends Factory
{
    protected $model = ReviewEvent::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'review_id' => Review::factory(),
            'user_id' => null,
            'action' => ReviewAction::Created,
            'reason' => null,
        ];
    }
}
