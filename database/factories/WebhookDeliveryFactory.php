<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEvent;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<WebhookDelivery>
 */
class WebhookDeliveryFactory extends Factory
{
    protected $model = WebhookDelivery::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'webhook_endpoint_id' => WebhookEndpoint::factory(),
            'event' => WebhookEvent::Ping,
            'event_uuid' => (string) Str::uuid(),
            'payload' => '{}',
            'payload_sha256' => hash('sha256', '{}'),
            'payload_bytes' => 2,
            'status' => WebhookDeliveryStatus::Pending,
            'next_attempt_at' => now(),
        ];
    }
}
