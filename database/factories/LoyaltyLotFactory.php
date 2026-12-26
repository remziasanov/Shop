<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\LoyaltyOperation;
use App\Models\Customer;
use App\Models\LoyaltyLot;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LoyaltyLot>
 */
class LoyaltyLotFactory extends Factory
{
    protected $model = LoyaltyLot::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'customer_id' => Customer::factory(),
            'source' => LoyaltyOperation::Accrual,
            'amount' => 100,
            'remaining' => 100,
            'available_at' => now(),
            'activated_at' => now(),
            'expires_at' => now()->addYear()->endOfDay(),
        ];
    }
}
