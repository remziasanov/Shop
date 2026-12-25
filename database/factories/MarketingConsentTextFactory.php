<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\MarketingConsentText;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MarketingConsentText>
 */
class MarketingConsentTextFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'label' => 'Хочу получать новости и предложения',
            'created_at' => now(),
        ];
    }
}
