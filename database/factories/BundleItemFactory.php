<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\BundleItem;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BundleItem>
 */
class BundleItemFactory extends Factory
{
    protected $model = BundleItem::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'bundle_id' => Product::factory()->bundle(),
            'product_id' => Product::factory(),
            'variant_id' => null,
            'variant_key' => 0,
            'qty' => 1,
            'sort_order' => 0,
        ];
    }

    public function of(Product|ProductVariant $unit, int $qty = 1): static
    {
        return $this->state(fn (): array => $unit instanceof ProductVariant
            ? ['product_id' => $unit->product_id, 'variant_id' => $unit->id, 'variant_key' => $unit->id, 'qty' => $qty]
            : ['product_id' => $unit->id, 'variant_id' => null, 'variant_key' => 0, 'qty' => $qty]);
    }
}
