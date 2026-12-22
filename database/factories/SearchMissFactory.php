<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\SearchMiss;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Aggregated search miss (SR-05).
 *
 * @extends Factory<SearchMiss>
 */
class SearchMissFactory extends Factory
{
    protected $model = SearchMiss::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'query' => fake()->unique()->lexify('query ??????'),
            'hits' => 1,
            'last_seen_at' => now(),
        ];
    }
}
