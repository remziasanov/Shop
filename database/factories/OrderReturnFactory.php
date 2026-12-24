<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ReturnReason;
use App\Enums\StockDocumentStatus;
use App\Models\Order;
use App\Models\OrderReturn;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrderReturn>
 */
class OrderReturnFactory extends Factory
{
    protected $model = OrderReturn::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'number' => 'ВЗ-'.$this->faker->unique()->numerify('######'),
            'order_id' => Order::factory(),
            'status' => StockDocumentStatus::Draft,
            'reason' => ReturnReason::NotSuitable,
        ];
    }

    public function posted(): static
    {
        return $this->state(fn (): array => ['status' => StockDocumentStatus::Posted, 'posted_at' => now()]);
    }
}
