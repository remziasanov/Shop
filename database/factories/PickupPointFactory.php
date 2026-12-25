<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\CarrierCode;
use App\Enums\PickupPointType;
use App\Models\PickupPoint;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PickupPoint>
 */
class PickupPointFactory extends Factory
{
    protected $model = PickupPoint::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'carrier' => CarrierCode::Cdek,
            'code' => strtoupper(fake()->unique()->bothify('??####')),
            'type' => PickupPointType::Office,
            'name' => 'Пункт '.fake()->numberBetween(1, 999),
            'region_code' => '63',
            'city' => 'Самара',
            'city_key' => 'самара',
            'address' => 'ул. Примерная, '.fake()->numberBetween(1, 200),
            'address_key' => 'примерная',
            'is_active' => true,
            'hidden_by_staff' => false,
            'sync_no' => 1,
        ];
    }
}
