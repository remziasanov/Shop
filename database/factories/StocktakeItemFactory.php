<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Product;
use App\Models\Stocktake;
use App\Models\StocktakeItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StocktakeItem>
 */
class StocktakeItemFactory extends Factory
{
    protected $model = StocktakeItem::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'stocktake_id' => Stocktake::factory(),
            'product_id' => Product::factory(),
            'variant_id' => null,
            'sku' => strtoupper($this->faker->unique()->bothify('ST-######')),
            'name' => $this->faker->words(3, true),
            'book_qty' => 10,
        ];
    }
}
