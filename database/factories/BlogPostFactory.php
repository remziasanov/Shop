<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\BlogPostStatus;
use App\Models\BlogPost;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<BlogPost>
 */
class BlogPostFactory extends Factory
{
    protected $model = BlogPost::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $title = ucfirst($this->faker->unique()->words(4, true));

        return [
            'title' => $title,
            'slug' => Str::slug($title),
            'excerpt' => $this->faker->sentence(10),
            'content' => '<p>'.$this->faker->sentence(12).'</p>',
            'status' => BlogPostStatus::Draft,
            'noindex' => false,
        ];
    }

    /** Published; a future date makes the article scheduled. */
    public function published(?DateTimeInterface $at = null): static
    {
        return $this->state(fn (): array => ['status' => BlogPostStatus::Published, 'published_at' => $at ?? now()->subDay()]);
    }
}
