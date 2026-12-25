<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\DeliveryZone;
use App\Models\DeliveryZoneRate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DeliveryZoneRate>
 */
class DeliveryZoneRateFactory extends Factory
{
    protected $model = DeliveryZoneRate::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'zone_id' => DeliveryZone::factory(),
            'method_code' => 'kurer',
            'weight_to_g' => null,
            'price' => '300.00',
            'days_min' => 1,
            'days_max' => 3,
            'extra_per_kg' => null,
        ];
    }
}
