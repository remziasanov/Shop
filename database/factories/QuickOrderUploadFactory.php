<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\QuickOrderUploadStatus;
use App\Models\Customer;
use App\Models\QuickOrderUpload;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<QuickOrderUpload>
 */
class QuickOrderUploadFactory extends Factory
{
    protected $model = QuickOrderUpload::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'customer_id' => Customer::factory(),
            'cart_id' => null,
            'path' => 'quick-order/'.Str::uuid().'.xlsx',
            'status' => QuickOrderUploadStatus::Pending,
        ];
    }
}
