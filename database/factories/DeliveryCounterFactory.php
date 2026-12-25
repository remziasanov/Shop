<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\DeliveryCounter;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DeliveryCounter>
 */
class DeliveryCounterFactory extends Factory
{
    protected $model = DeliveryCounter::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'day' => now()->toDateString(),
            'name' => 'hints'.fake()->unique()->numberBetween(1, 1_000_000),
            'value' => 0,
        ];
    }
}
