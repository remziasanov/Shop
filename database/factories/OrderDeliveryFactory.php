<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\DeliveryKind;
use App\Enums\DeliveryPriceSource;
use App\Models\Order;
use App\Models\OrderDelivery;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrderDelivery>
 */
class OrderDeliveryFactory extends Factory
{
    protected $model = OrderDelivery::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'kind' => DeliveryKind::Zones,
            'method_code' => 'kurer',
            'region_code' => '63',
            'city' => 'Самара',
            'city_key' => 'самара',
            'price_source' => DeliveryPriceSource::Zone,
            'price_confirmed' => true,
            'calculated_price' => '300.00',
        ];
    }
}
