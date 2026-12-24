<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Product;
use App\Models\StockReceipt;
use App\Models\StockReceiptItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StockReceiptItem>
 */
class StockReceiptItemFactory extends Factory
{
    protected $model = StockReceiptItem::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'receipt_id' => StockReceipt::factory(),
            'product_id' => Product::factory(),
            'variant_id' => null,
            'sku' => strtoupper($this->faker->unique()->bothify('RC-######')),
            'name' => $this->faker->words(3, true),
            'qty' => 1,
            'price' => '100.00',
            'total' => '100.00',
        ];
    }
}
