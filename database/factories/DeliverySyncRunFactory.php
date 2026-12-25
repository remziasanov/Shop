<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\CarrierCode;
use App\Enums\SyncRunState;
use App\Models\DeliverySyncRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DeliverySyncRun>
 */
class DeliverySyncRunFactory extends Factory
{
    protected $model = DeliverySyncRun::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'carrier' => CarrierCode::Cdek,
            'sync_no' => fake()->unique()->numberBetween(1, 1_000_000),
            'state' => SyncRunState::Done,
            'started_at' => now(),
            'finished_at' => now(),
        ];
    }
}
