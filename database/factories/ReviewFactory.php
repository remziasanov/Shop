<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ReviewStatus;
use App\Models\Product;
use App\Models\Review;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Fake reviews with generic texts.
 *
 * @extends Factory<Review>
 */
class ReviewFactory extends Factory
{
    protected $model = Review::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'uuid' => (string) Str::uuid(),
            'product_id' => Product::factory(),
            'author_key' => 'x:'.Str::uuid(),
            'author_name' => $this->faker->firstName().' П.',
            'rating' => $this->faker->numberBetween(1, 5),
            'body' => $this->faker->sentence(),
            'status' => ReviewStatus::Pending,
            'consent_at' => now(),
        ];
    }

    public function published(): static
    {
        return $this->state(fn (): array => ['status' => ReviewStatus::Published, 'published_at' => now()]);
    }

    public function rejected(): static
    {
        return $this->state(fn (): array => ['status' => ReviewStatus::Rejected, 'reject_reason' => 'Повтор', 'moderated_at' => now()]);
    }

    public function hidden(): static
    {
        return $this->state(fn (): array => ['status' => ReviewStatus::Hidden, 'published_at' => now()->subDay(), 'moderated_at' => now()]);
    }

    public function verified(): static
    {
        return $this->state(fn (): array => ['verified_purchase' => true]);
    }
}
