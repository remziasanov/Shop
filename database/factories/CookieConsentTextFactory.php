<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\CookieConsentText;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CookieConsentText>
 */
class CookieConsentTextFactory extends Factory
{
    protected $model = CookieConsentText::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $body = (string) json_encode(['banner' => fake()->unique()->sentence()], JSON_UNESCAPED_UNICODE);

        return ['hash' => hash('sha256', $body), 'body' => $body, 'created_at' => now()];
    }
}
