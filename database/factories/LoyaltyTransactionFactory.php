<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\LoyaltyOperation;
use App\Models\Customer;
use App\Models\LoyaltyTransaction;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LoyaltyTransaction>
 */
class LoyaltyTransactionFactory extends Factory
{
    protected $model = LoyaltyTransaction::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'customer_id' => Customer::factory(),
            'kind' => LoyaltyOperation::Accrual,
            'points' => 100,
            'total_after' => 100,
            'created_at' => now(),
        ];
    }
}
