<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Review;
use App\Models\ReviewPhoto;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewPhoto>
 */
class ReviewPhotoFactory extends Factory
{
    protected $model = ReviewPhoto::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'review_id' => Review::factory(),
            'path' => 'reviews/1/'.$this->faker->regexify('[a-f0-9]{32}').'.jpg',
            'thumb_path' => 'reviews/1/'.$this->faker->regexify('[a-f0-9]{32}').'.jpg',
            'width' => 1200,
            'height' => 900,
            'sort' => 0,
        ];
    }
}
