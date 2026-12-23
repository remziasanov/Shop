<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\ReportDailyProduct;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReportDailyProduct>
 */
class ReportDailyProductFactory extends Factory
{
    protected $model = ReportDailyProduct::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'day' => now()->subDays($this->faker->unique()->numberBetween(0, 3000))->toDateString(),
            'product_id' => 0,
            'variant_id' => 0,
            'category_id' => 0,
            'orders_count' => 1,
            'qty' => 1,
            'goods_total' => '1000.00',
            'costed_qty' => 0,
            'costed_goods_total' => '0.00',
            'cost_total' => '0.00',
        ];
    }
}
