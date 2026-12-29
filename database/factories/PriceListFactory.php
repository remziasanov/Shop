<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\PriceList;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PriceList>
 */
class PriceListFactory extends Factory
{
    protected $model = PriceList::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Price list '.fake()->unique()->numberBetween(1, 99999),
            'code' => 'pl-'.fake()->unique()->numberBetween(1, 999999),
            'is_active' => true,
            'version' => 1,
        ];
    }
}
