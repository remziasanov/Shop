<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\StocktakeStatus;
use App\Models\Stocktake;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Stocktake>
 */
class StocktakeFactory extends Factory
{
    protected $model = Stocktake::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'number' => 'ИН-'.$this->faker->unique()->numerify('######'),
            'status' => StocktakeStatus::Draft,
            'snapshot_at' => now(),
        ];
    }

    public function posted(): static
    {
        return $this->state(fn (): array => ['status' => StocktakeStatus::Posted, 'posted_at' => now()]);
    }
}
