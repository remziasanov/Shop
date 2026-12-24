<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\StatusChangeSource;
use App\Enums\StockMovementReason;
use App\Models\Product;
use App\Models\StockMovement;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StockMovement>
 */
class StockMovementFactory extends Factory
{
    protected $model = StockMovement::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'product_id' => Product::factory(),
            'variant_id' => null,
            'is_variant_row' => false,
            'sku' => strtoupper($this->faker->unique()->bothify('SM-######')),
            'variant_label' => null,
            'reason' => StockMovementReason::Manual,
            'stock_before' => 10,
            'stock_after' => 8,
            'reserved_before' => 0,
            'reserved_after' => 0,
            'stock_delta' => -2,
            'reserved_delta' => 0,
            'source_type' => null,
            'source_id' => null,
            'source_number' => null,
            'user_id' => null,
            'actor' => StatusChangeSource::System,
            'comment' => null,
            'created_at' => now(),
        ];
    }
}
