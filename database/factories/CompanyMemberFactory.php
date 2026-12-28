<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\CompanyMemberStatus;
use App\Enums\CompanyRole;
use App\Models\CompanyMember;
use App\Models\Customer;
use App\Models\CustomerCompany;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CompanyMember>
 */
class CompanyMemberFactory extends Factory
{
    protected $model = CompanyMember::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'customer_company_id' => CustomerCompany::factory(),
            'customer_id' => Customer::factory(),
            'role' => CompanyRole::Buyer,
            'status' => CompanyMemberStatus::Active,
            'joined_at' => now(),
        ];
    }
}
