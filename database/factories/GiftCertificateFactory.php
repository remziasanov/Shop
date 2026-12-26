<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\CertificateBasis;
use App\Enums\GiftCertificateStatus;
use App\Models\GiftCertificate;
use App\Services\Certificates\CertificateCode;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Crypt;

/**
 * @extends Factory<GiftCertificate>
 */
class GiftCertificateFactory extends Factory
{
    protected $model = GiftCertificate::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        // A code of the certificate alphabet; the hash and the encrypted copy match it (GC-03).
        $code = app(CertificateCode::class)->generate();

        return [
            'number' => 'ПС-'.$this->faker->unique()->numerify('9#####'),
            'code_hash' => app(CertificateCode::class)->hash($code),
            'code_encrypted' => Crypt::encryptString($code),
            'code_tail' => substr($code, -4),
            'initial_amount' => '1000.00',
            'balance' => '1000.00',
            'status' => GiftCertificateStatus::Active,
            'expires_at' => now()->addYear()->endOfDay(),
            'basis' => CertificateBasis::Gift,
            'reason' => 'Тест',
        ];
    }
}
