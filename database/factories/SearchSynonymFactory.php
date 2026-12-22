<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\SearchSynonym;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Synonym group (SR-01).
 *
 * @extends Factory<SearchSynonym>
 */
class SearchSynonymFactory extends Factory
{
    protected $model = SearchSynonym::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'words' => [fake()->unique()->lexify('word????'), fake()->unique()->lexify('word????')],
            'is_active' => true,
        ];
    }
}
