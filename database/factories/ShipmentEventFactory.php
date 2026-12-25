<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\DeliveryState;
use App\Models\Shipment;
use App\Models\ShipmentEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ShipmentEvent>
 */
class ShipmentEventFactory extends Factory
{
    protected $model = ShipmentEvent::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shipment_id' => Shipment::factory(),
            'delivery_state' => DeliveryState::Accepted,
            'code' => 'S'.fake()->unique()->numberBetween(1, 1_000_000),
            'happened_at' => now(),
        ];
    }
}
