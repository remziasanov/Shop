<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ReferralStatus;
use App\Models\Customer;
use App\Models\LoyaltyReferral;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LoyaltyReferral>
 */
class LoyaltyReferralFactory extends Factory
{
    protected $model = LoyaltyReferral::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'referrer_id' => Customer::factory(),
            'friend_id' => Customer::factory(),
            'status' => ReferralStatus::Registered,
        ];
    }
}
