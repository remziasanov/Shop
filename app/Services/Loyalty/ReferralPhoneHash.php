<?php

declare(strict_types=1);

namespace App\Services\Loyalty;

use App\Services\PhoneVerification\PhoneVerificationService;
use Illuminate\Contracts\Encryption\Encrypter;

/**
 * LP-41, NF-154: the HMAC of a friend's verified phone under a sub-key of the application key. It survives the
 * anonymization of the friend, so a deleted account cannot earn the bonus again.
 */
final class ReferralPhoneHash
{
    /** Label of the sub-key, so the application key is not used for two purposes. */
    private const PURPOSE = 'referral-friend-phone';

    public function __construct(private readonly Encrypter $encrypter) {}

    public function make(#[\SensitiveParameter] string $phone): ?string
    {
        $canonical = PhoneVerificationService::canonical($phone);

        return $canonical === null ? null : hash_hmac('sha256', $canonical, hash_hmac('sha256', self::PURPOSE, $this->encrypter->getKey(), true));
    }
}
