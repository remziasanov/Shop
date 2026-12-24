<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ReturnDisposition;
use App\Models\OrderItem;
use App\Models\OrderReturn;
use App\Models\OrderReturnItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrderReturnItem>
 */
class OrderReturnItemFactory extends Factory
{
    protected $model = OrderReturnItem::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'return_id' => OrderReturn::factory(),
            'order_item_id' => OrderItem::factory(),
            'qty' => 1,
            'disposition' => ReturnDisposition::Restock,
            'amount' => '100.00',
        ];
    }
}
