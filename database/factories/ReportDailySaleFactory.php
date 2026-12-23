<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ReportDimension;
use App\Models\ReportDailySale;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReportDailySale>
 */
class ReportDailySaleFactory extends Factory
{
    protected $model = ReportDailySale::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'day' => now()->subDays($this->faker->unique()->numberBetween(0, 3000))->toDateString(),
            'dimension' => ReportDimension::Total,
            'dim_key' => '',
            'label' => null,
            'orders_count' => 1,
            'items_qty' => 1,
            'goods_total' => '1000.00',
            'discount_total' => '0.00',
            'delivery_total' => '0.00',
            'revenue' => '1000.00',
            'costed_goods_total' => '0.00',
            'cost_total' => '0.00',
        ];
    }
}
