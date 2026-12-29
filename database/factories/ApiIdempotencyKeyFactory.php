<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ApiIdempotencyState;
use App\Models\ApiIdempotencyKey;
use App\Models\ApiToken;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ApiIdempotencyKey>
 */
class ApiIdempotencyKeyFactory extends Factory
{
    protected $model = ApiIdempotencyKey::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'api_token_id' => ApiToken::factory(),
            'key' => (string) Str::uuid(),
            'body_sha256' => hash('sha256', '{}'),
            'state' => ApiIdempotencyState::Processing,
            'created_at' => now(),
        ];
    }
}
