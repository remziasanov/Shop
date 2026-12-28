<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ExchangeDirection;
use App\Enums\ExchangeRunState;
use App\Models\ExchangeRun;
use App\Models\ExchangeSource;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ExchangeRun>
 */
class ExchangeRunFactory extends Factory
{
    protected $model = ExchangeRun::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'exchange_source_id' => ExchangeSource::factory(),
            'direction' => ExchangeDirection::In,
            'state' => ExchangeRunState::Unchanged,
            'started_at' => now(),
        ];
    }
}
