<?php

declare(strict_types=1);

namespace App\Services\Certificates;

use App\Models\GiftCertificate;
use App\Services\Promo\PromoBatchGenerator;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;

/**
 * GC-03, D-342: the code of a certificate. 16 characters of an alphabet without look-alikes from a CSPRNG, found by an
 * HMAC of the application key, kept only encrypted. A code is never logged, put into an exception or a URL.
 */
final class CertificateCode
{
    public const LENGTH = 16;

    public const GROUP = 4;

    /** Label of the sub-key of the lookup hash, so the application key is not used for two purposes. */
    private const HASH_PURPOSE = 'gift-certificate-code';

    public function __construct(private readonly Encrypter $encrypter) {}

    public function generate(): string
    {
        $alphabet = PromoBatchGenerator::ALPHABET;
        $max = strlen($alphabet) - 1;
        $code = '';

        for ($i = 0; $i < self::LENGTH; $i++) {
            $code .= $alphabet[random_int(0, $max)];
        }

        return $code;
    }

    /**
     * Upper case without spaces and dashes; null for anything that cannot be a code (no database query then).
     */
    public function normalize(#[\SensitiveParameter] ?string $input): ?string
    {
        if ($input === null || strlen($input) > 100) {
            return null;
        }

        $code = strtoupper(preg_replace('/[\s\-\x{00A0}\x{2010}-\x{2015}]+/u', '', $input) ?? '');

        return preg_match('/^['.PromoBatchGenerator::ALPHABET.']{'.self::LENGTH.'}$/', $code) === 1 ? $code : null;
    }

    public function hash(#[\SensitiveParameter] string $code): string
    {
        return hash_hmac('sha256', $code, hash_hmac('sha256', self::HASH_PURPOSE, $this->encrypter->getKey(), true));
    }

    /** «K7MQ-2PRX-9WTD-7KQ2». */
    public function format(#[\SensitiveParameter] string $code): string
    {
        return implode('-', str_split($code, self::GROUP));
    }

    public function encrypt(#[\SensitiveParameter] string $code): string
    {
        return Crypt::encryptString($code);
    }

    /**
     * The stored code of a certificate (lists do not select the column; a bulk reader may select it to save the query).
     * Callers check the right and write the journal.
     *
     * @throws DecryptException the application key has changed
     */
    public function decrypt(GiftCertificate $certificate): string
    {
        $encrypted = $certificate->getAttributes()['code_encrypted']
            ?? GiftCertificate::query()->whereKey($certificate->getKey())->value('code_encrypted');

        return Crypt::decryptString((string) $encrypted);
    }
}
