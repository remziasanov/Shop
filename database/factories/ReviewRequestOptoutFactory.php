<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\ReviewRequestOptout;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewRequestOptout>
 */
class ReviewRequestOptoutFactory extends Factory
{
    protected $model = ReviewRequestOptout::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'email_key' => hash('sha256', $this->faker->unique()->safeEmail()),
        ];
    }
}
