<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\CertificateOperation;
use App\Models\GiftCertificate;
use App\Models\GiftCertificateTransaction;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GiftCertificateTransaction>
 */
class GiftCertificateTransactionFactory extends Factory
{
    protected $model = GiftCertificateTransaction::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'gift_certificate_id' => GiftCertificate::factory(),
            'kind' => CertificateOperation::Issue,
            'amount' => '1000.00',
            'balance_after' => '1000.00',
            'created_at' => now(),
        ];
    }
}
