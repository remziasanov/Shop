<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\DeliveryRequestOperation;
use App\Enums\DeliveryRequestOutcome;
use App\Models\DeliveryRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DeliveryRequest>
 */
class DeliveryRequestFactory extends Factory
{
    protected $model = DeliveryRequest::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'carrier' => 'cdek',
            'operation' => DeliveryRequestOperation::Quote,
            'outcome' => DeliveryRequestOutcome::Ok,
            'duration_ms' => 100,
        ];
    }
}
