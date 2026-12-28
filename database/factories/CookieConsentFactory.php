<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\CookieConsentAction;
use App\Enums\CookieConsentChannel;
use App\Enums\CookieConsentSource;
use App\Models\CookieConsent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CookieConsent>
 */
class CookieConsentFactory extends Factory
{
    protected $model = CookieConsent::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'customer_id' => null,
            'analytics' => true,
            'marketing' => false,
            'action' => CookieConsentAction::Custom,
            'source' => CookieConsentSource::Banner,
            'channel' => CookieConsentChannel::Site,
            'text_hash' => hash('sha256', 'text'),
            'ip' => '203.0.113.0',
            'user_agent' => null,
            'created_at' => now(),
        ];
    }
}
