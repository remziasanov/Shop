<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\FeedBuildStatus;
use App\Enums\FeedBuildTrigger;
use App\Models\FeedBuild;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A finished feed build (FD-09).
 *
 * @extends Factory<FeedBuild>
 */
class FeedBuildFactory extends Factory
{
    protected $model = FeedBuild::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'run' => (string) Str::uuid(),
            'status' => FeedBuildStatus::Completed,
            'trigger' => FeedBuildTrigger::Schedule,
            'offers_count' => 10,
            'skipped' => [],
            'bytes' => 2048,
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ];
    }

    public function running(): static
    {
        return $this->state(fn (): array => [
            'status' => FeedBuildStatus::Running,
            'offers_count' => 0,
            'bytes' => null,
            'finished_at' => null,
        ]);
    }
}
