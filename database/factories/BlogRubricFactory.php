<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\BlogRubric;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<BlogRubric>
 */
class BlogRubricFactory extends Factory
{
    protected $model = BlogRubric::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $name = ucfirst($this->faker->unique()->words(2, true));

        return [
            'name' => $name,
            'slug' => Str::slug($name),
            'description' => null,
            'is_active' => true,
            'sort_order' => 0,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => ['is_active' => false]);
    }
}
