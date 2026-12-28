<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\AutomationRunResult;
use App\Enums\AutomationTrigger;
use App\Models\AutomationRule;
use App\Models\AutomationRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AutomationRun>
 */
class AutomationRunFactory extends Factory
{
    protected $model = AutomationRun::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'automation_rule_id' => AutomationRule::factory(),
            'event' => AutomationTrigger::OrderCreated,
            'subject_type' => 'order',
            'subject_id' => fake()->unique()->numberBetween(1, 999999),
            'event_key' => 'created',
            'result' => AutomationRunResult::Done,
            'created_at' => now(),
        ];
    }
}
