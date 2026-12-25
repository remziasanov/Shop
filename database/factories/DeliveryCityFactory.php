<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\DeliveryCity;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DeliveryCity>
 */
class DeliveryCityFactory extends Factory
{
    protected $model = DeliveryCity::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'region_code' => '63',
            'name' => 'Город '.fake()->unique()->numberBetween(1, 1_000_000),
            'city_key' => 'город'.fake()->unique()->numberBetween(1, 1_000_000),
            'points_count' => 0,
        ];
    }
}
