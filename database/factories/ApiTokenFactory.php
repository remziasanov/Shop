<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ApiAbility;
use App\Models\ApiToken;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ApiToken>
 */
class ApiTokenFactory extends Factory
{
    protected $model = ApiToken::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Token '.fake()->unique()->numberBetween(1, 99999),
            'token_prefix' => 'shp_'.Str::random(4),
            'token_hash' => hash('sha256', Str::random(40)),
            'abilities' => [ApiAbility::OrdersRead->value],
            'allowed_ips' => null,
            'expires_at' => now()->addYear(),
        ];
    }
}
