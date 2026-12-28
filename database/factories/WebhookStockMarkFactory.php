<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Product;
use App\Models\WebhookStockMark;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WebhookStockMark>
 */
class WebhookStockMarkFactory extends Factory
{
    protected $model = WebhookStockMark::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'product_id' => Product::factory(),
            'variant_key' => 0,
            'marked_at' => now(),
        ];
    }
}
