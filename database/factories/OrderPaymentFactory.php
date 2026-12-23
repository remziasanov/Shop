<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\PaymentKind;
use App\Enums\StatusChangeSource;
use App\Models\Order;
use App\Models\OrderPayment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrderPayment>
 */
class OrderPaymentFactory extends Factory
{
    protected $model = OrderPayment::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'kind' => PaymentKind::Payment,
            'amount' => '1000.00',
            'method' => null,
            'paid_at' => now(),
            'comment' => null,
            'user_id' => null,
            'source' => StatusChangeSource::Admin,
        ];
    }

    public function refund(): static
    {
        return $this->state(fn (): array => ['kind' => PaymentKind::Refund, 'comment' => 'Возврат']);
    }

    public function voided(): static
    {
        return $this->afterCreating(fn (OrderPayment $payment) => $payment->forceFill(['voided_at' => now()])->save());
    }
}
