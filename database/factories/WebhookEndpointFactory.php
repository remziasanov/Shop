<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\OrderType;
use App\Enums\WebhookEvent;
use App\Models\WebhookEndpoint;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<WebhookEndpoint>
 */
class WebhookEndpointFactory extends Factory
{
    protected $model = WebhookEndpoint::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Webhook '.fake()->unique()->numberBetween(1, 99999),
            'url' => 'https://hooks.example.com/shop',
            'url_host' => 'hooks.example.com',
            'secret' => 'whsec_'.Str::random(43),
            'events' => [WebhookEvent::OrderCreated->value],
            'request_types' => [OrderType::Order->value],
            'with_contacts' => false,
            'is_active' => true,
        ];
    }
}
