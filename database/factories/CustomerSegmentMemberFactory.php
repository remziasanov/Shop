<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Customer;
use App\Models\CustomerSegment;
use App\Models\CustomerSegmentMember;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CustomerSegmentMember>
 */
class CustomerSegmentMemberFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'segment_id' => CustomerSegment::factory(),
            'customer_id' => Customer::factory(),
            'build_no' => 1,
        ];
    }
}
