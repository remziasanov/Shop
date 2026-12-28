<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\TagKind;
use App\Enums\TagTone;
use App\Models\Tag;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Tag>
 */
class TagFactory extends Factory
{
    protected $model = Tag::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kind' => TagKind::Order,
            'name' => 'Tag '.fake()->unique()->numberBetween(1, 99999),
            'tone' => TagTone::Info,
            'position' => 0,
        ];
    }
}
