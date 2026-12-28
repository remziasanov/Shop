<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\TagKind;
use App\Models\Customer;
use App\Models\CustomerTag;
use App\Models\Tag;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CustomerTag>
 */
class CustomerTagFactory extends Factory
{
    protected $model = CustomerTag::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'customer_id' => Customer::factory(),
            'tag_id' => Tag::factory()->state(['kind' => TagKind::Customer]),
            'created_at' => now(),
        ];
    }
}
