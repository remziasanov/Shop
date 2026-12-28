<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\StaffSignInChannel;
use App\Enums\StaffSignInMethod;
use App\Enums\StaffSignInResult;
use App\Models\StaffSignIn;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StaffSignIn>
 */
class StaffSignInFactory extends Factory
{
    protected $model = StaffSignIn::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => null,
            'login_hash' => hash('sha256', fake()->unique()->safeEmail()),
            'channel' => StaffSignInChannel::Admin,
            'result' => StaffSignInResult::Success,
            'reason' => null,
            'method' => StaffSignInMethod::PasswordOnly,
            'ip' => '203.0.113.'.fake()->numberBetween(1, 254),
            'device_hash' => null,
            'new_device' => false,
            'user_agent' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/120.0 Safari/537.36',
            'created_at' => now(),
        ];
    }
}
