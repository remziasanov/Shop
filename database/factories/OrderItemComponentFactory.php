<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\OrderItem;
use App\Models\OrderItemComponent;
use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrderItemComponent>
 */
class OrderItemComponentFactory extends Factory
{
    protected $model = OrderItemComponent::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_item_id' => OrderItem::factory()->state(['is_bundle' => true]),
            'product_id' => Product::factory(),
            'variant_id' => null,
            'sku' => strtoupper($this->faker->unique()->bothify('??-######')),
            'name' => 'Товар '.$this->faker->bothify('??-###'),
            'unit' => 'шт',
            'unit_qty' => 1,
            'qty' => 1,
            'amount' => '0.00',
            'cost_price' => null,
        ];
    }
}
