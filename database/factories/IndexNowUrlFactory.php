<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\IndexNowUrl;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An IndexNow address, queued by default (FD-17); the hash is filled by the model.
 *
 * @extends Factory<IndexNowUrl>
 */
class IndexNowUrlFactory extends Factory
{
    protected $model = IndexNowUrl::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'path' => '/product/'.fake()->unique()->slug(3),
            'attempts' => 0,
            'is_queued' => true,
        ];
    }

    public function sent(): static
    {
        return $this->state(fn (): array => ['is_queued' => false, 'sent_at' => now()]);
    }
}
