<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\BundleItem;
use App\Models\BundleItemVariant;
use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BundleItemVariant>
 */
class BundleItemVariantFactory extends Factory
{
    protected $model = BundleItemVariant::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'bundle_item_id' => BundleItem::factory()->choiceList(),
            'variant_id' => ProductVariant::factory(),
        ];
    }
}
