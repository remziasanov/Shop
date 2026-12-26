<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Customer;
use App\Models\LoyaltyAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LoyaltyAccount>
 */
class LoyaltyAccountFactory extends Factory
{
    protected $model = LoyaltyAccount::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['customer_id' => Customer::factory(), 'balance' => 0, 'pending' => 0, 'debt' => 0];
    }
}
