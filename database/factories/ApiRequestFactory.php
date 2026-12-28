<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\ApiRequest;
use App\Models\ApiToken;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ApiRequest>
 */
class ApiRequestFactory extends Factory
{
    protected $model = ApiRequest::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'api_token_id' => ApiToken::factory(),
            'method' => 'GET',
            'route' => 'api.v1.ping',
            'status' => 200,
            'duration_ms' => 5,
            'ip' => '203.0.113.10',
            'created_at' => now(),
        ];
    }
}
