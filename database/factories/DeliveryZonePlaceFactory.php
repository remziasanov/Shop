<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ZonePlaceType;
use App\Models\DeliveryZone;
use App\Models\DeliveryZonePlace;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DeliveryZonePlace>
 */
class DeliveryZonePlaceFactory extends Factory
{
    protected $model = DeliveryZonePlace::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'zone_id' => DeliveryZone::factory(),
            'type' => ZonePlaceType::City,
            'region_code' => '63',
            'value' => 'город'.fake()->unique()->numberBetween(1, 1_000_000),
        ];
    }
}
