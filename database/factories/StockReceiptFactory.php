<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\StockDocumentStatus;
use App\Models\StockReceipt;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StockReceipt>
 */
class StockReceiptFactory extends Factory
{
    protected $model = StockReceipt::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'number' => 'ПР-'.$this->faker->unique()->numerify('######'),
            'status' => StockDocumentStatus::Draft,
            'supplier' => $this->faker->company(),
        ];
    }

    public function posted(): static
    {
        return $this->state(fn (): array => ['status' => StockDocumentStatus::Posted, 'posted_at' => now()]);
    }
}
