<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\StockSubscriptionChannel;
use App\Models\Product;
use App\Models\StockSubscription;
use App\Models\TelegramAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Fake «back in stock» subscriptions: example.com addresses only.
 *
 * @extends Factory<StockSubscription>
 */
class StockSubscriptionFactory extends Factory
{
    protected $model = StockSubscription::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'product_id' => Product::factory(),
            'channel' => StockSubscriptionChannel::Email,
            'email' => fake()->unique()->safeEmail(),
            'recipient_key' => fn (array $attributes): string => StockSubscription::emailKey((string) $attributes['email']),
            'consent_at' => now(),
            'consent_ip' => '192.0.2.1',
            'expires_at' => now()->addDays(180),
        ];
    }

    public function telegram(?TelegramAccount $account = null): static
    {
        return $this->state(function () use ($account): array {
            $account ??= TelegramAccount::factory()->create();

            return [
                'channel' => StockSubscriptionChannel::Telegram,
                'email' => null,
                'telegram_account_id' => $account->id,
                'recipient_key' => StockSubscription::telegramKey($account->id),
            ];
        });
    }

    public function notified(): static
    {
        return $this->state(fn (): array => ['notified_at' => now()]);
    }
}
