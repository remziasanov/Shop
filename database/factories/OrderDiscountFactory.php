<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\DiscountRuleType;
use App\Models\Order;
use App\Models\OrderDiscount;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrderDiscount>
 */
class OrderDiscountFactory extends Factory
{
    protected $model = OrderDiscount::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'discount_rule_id' => null,
            'name' => 'Автоматическая скидка',
            'type' => DiscountRuleType::Percent,
            'value' => '10.00',
            'amount' => '100.00',
            'position' => 0,
        ];
    }
}
