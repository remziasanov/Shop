<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\MarketingChannel;
use App\Enums\MarketingConsentAction;
use App\Enums\MarketingConsentSource;
use App\Models\Customer;
use App\Models\MarketingConsent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MarketingConsent>
 */
class MarketingConsentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'customer_id' => Customer::factory(),
            'email_key' => hash('sha256', fake()->unique()->safeEmail()),
            'channel' => MarketingChannel::Email,
            'action' => MarketingConsentAction::Granted,
            'source' => MarketingConsentSource::Account,
            'created_at' => now(),
        ];
    }
}
