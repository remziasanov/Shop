<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\MarketingChannel;
use App\Enums\MarketingMessageKind;
use App\Enums\MarketingMessageStatus;
use App\Models\Customer;
use App\Models\MarketingMessage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MarketingMessage>
 */
class MarketingMessageFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kind' => MarketingMessageKind::Mailing,
            'channel' => MarketingChannel::Email,
            'customer_id' => Customer::factory(),
            'dedupe_key' => 'test:'.fake()->unique()->uuid(),
            'priority' => 5,
        ];
    }

    public function sent(): static
    {
        return $this->afterCreating(function (MarketingMessage $message): void {
            $message->forceFill(['status' => MarketingMessageStatus::Sent, 'sent_at' => $message->sent_at ?? now()])->save();
        });
    }
}
