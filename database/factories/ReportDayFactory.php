<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\ReportDay;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReportDay>
 */
class ReportDayFactory extends Factory
{
    protected $model = ReportDay::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'day' => now()->subDays($this->faker->unique()->numberBetween(0, 3000))->toDateString(),
            'dirty_at' => null,
            'computed_at' => now(),
        ];
    }

    public function dirty(): static
    {
        return $this->state(fn (): array => ['dirty_at' => now(), 'computed_at' => null]);
    }
}
