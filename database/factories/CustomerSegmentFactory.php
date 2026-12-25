<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\CustomerSegment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CustomerSegment>
 */
class CustomerSegmentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'demo '.fake()->unique()->word(),
            'conditions' => [['type' => 'orders_count', 'from' => 1]],
        ];
    }
}
