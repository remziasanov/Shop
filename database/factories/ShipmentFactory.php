<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\CarrierCode;
use App\Enums\ShipmentEnvironment;
use App\Enums\ShipmentState;
use App\Models\Order;
use App\Models\Shipment;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Shipment>
 */
class ShipmentFactory extends Factory
{
    protected $model = Shipment::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'uuid' => (string) Str::uuid(),
            'order_id' => Order::factory(),
            'carrier' => CarrierCode::Cdek,
            'environment' => ShipmentEnvironment::Test,
            'state' => ShipmentState::Draft,
            'cod_amount' => '0.00',
        ];
    }
}
