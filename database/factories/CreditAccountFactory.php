<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\CreditAccount;
use App\Models\Customer;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CreditAccount>
 */
class CreditAccountFactory extends Factory
{
    protected $model = CreditAccount::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'customer_id' => Customer::factory(),
            'customer_company_id' => null,
            'credit_limit' => '100000.00',
            'term_days' => 14,
            'is_active' => true,
        ];
    }
}
