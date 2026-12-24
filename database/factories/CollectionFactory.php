<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\CollectionMode;
use App\Models\Collection;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Collection>
 */
class CollectionFactory extends Factory
{
    protected $model = Collection::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $name = ucfirst($this->faker->unique()->words(3, true));

        return [
            'name' => $name,
            'slug' => Str::slug($name),
            'mode' => CollectionMode::Manual,
            'default_sort' => 'manual',
            'is_active' => false,
        ];
    }

    public function active(): static
    {
        return $this->state(fn (): array => ['is_active' => true]);
    }

    /** @param  array<string, mixed>  $rules */
    public function rules(array $rules): static
    {
        return $this->state(fn (): array => ['mode' => CollectionMode::Rules, 'default_sort' => 'default', 'rules' => $rules]);
    }
}
