<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Order;
use App\Models\OrderTag;
use App\Models\Tag;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrderTag>
 */
class OrderTagFactory extends Factory
{
    protected $model = OrderTag::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'tag_id' => Tag::factory(),
            'created_at' => now(),
        ];
    }
}
