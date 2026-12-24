<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\DiscountRuleType;
use App\Models\DiscountRule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Rules are created off (DS-01); use {@see active()}.
 *
 * @extends Factory<DiscountRule>
 */
class DiscountRuleFactory extends Factory
{
    protected $model = DiscountRule::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Rule '.$this->faker->unique()->numberBetween(1, 999999),
            'public_name' => null,
            'type' => DiscountRuleType::Percent,
            'value' => '10.00',
        ];
    }

    public function active(): static
    {
        return $this->state(fn (): array => ['is_active' => true]);
    }

    public function archived(): static
    {
        return $this->state(fn (): array => ['is_active' => false, 'archived_at' => now()]);
    }

    public function fixed(): static
    {
        return $this->state(fn (): array => ['type' => DiscountRuleType::Fixed, 'value' => '300.00']);
    }

    /** «2+1». */
    public function nthItem(): static
    {
        return $this->state(fn (): array => ['type' => DiscountRuleType::NthItem, 'value' => '100.00', 'buy_qty' => 2]);
    }
}
