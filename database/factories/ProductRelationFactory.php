<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ProductRelationType;
use App\Models\Product;
use App\Models\ProductRelation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Manual product link (RL-02).
 *
 * @extends Factory<ProductRelation>
 */
class ProductRelationFactory extends Factory
{
    protected $model = ProductRelation::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'product_id' => Product::factory(),
            'related_product_id' => Product::factory(),
            'type' => ProductRelationType::Similar,
            'sort_order' => 0,
        ];
    }
}
