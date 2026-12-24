<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\PromoTargetType;
use App\Models\DiscountRule;
use App\Models\DiscountRuleTarget;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DiscountRuleTarget>
 */
class DiscountRuleTargetFactory extends Factory
{
    protected $model = DiscountRuleTarget::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'discount_rule_id' => DiscountRule::factory(),
            'target_type' => PromoTargetType::Brand,
            'target_id' => null,
            'target_value' => $this->faker->word(),
        ];
    }
}
