<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\CertificateBasis;
use App\Enums\CertificateBatchStatus;
use App\Models\GiftCertificateBatch;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GiftCertificateBatch>
 */
class GiftCertificateBatchFactory extends Factory
{
    protected $model = GiftCertificateBatch::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Партия '.$this->faker->unique()->numerify('###'),
            'count' => 5,
            'amount' => '1000.00',
            'basis' => CertificateBasis::Gift,
            'reason' => 'Тест',
            'status' => CertificateBatchStatus::Pending,
            'issued' => 0,
        ];
    }
}
