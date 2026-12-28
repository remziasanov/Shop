<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\AutomationAction;
use App\Enums\AutomationTrigger;
use App\Models\AutomationRule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AutomationRule>
 */
class AutomationRuleFactory extends Factory
{
    protected $model = AutomationRule::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Rule '.fake()->unique()->numberBetween(1, 99999),
            'trigger' => AutomationTrigger::OrderCreated,
            'conditions' => [],
            'actions' => [['type' => AutomationAction::NotifyTelegram->value]],
            'is_active' => false,
            'position' => 0,
        ];
    }
}
