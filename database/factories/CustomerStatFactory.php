<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Customer;
use App\Models\CustomerStat;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CustomerStat>
 */
class CustomerStatFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'customer_id' => Customer::factory(),
            'orders_count' => 1,
            'orders_total' => 100000,
            'calculated_at' => now(),
        ];
    }
}
