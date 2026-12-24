<?php

declare(strict_types=1);

namespace App\Services\Reviews;

use App\Models\Customer;
use App\Services\Customers\EmailNormalizer;
use App\Services\PhoneVerification\PhoneVerificationService;

/**
 * RV-09: who wrote a review, without keeping the contact of a guest: `c:{customer}`, `e:`/`p:` with an HMAC of the
 * canonical e-mail or the E.164 phone, `x:{uuid}` for an anonymized review.
 */
final class ReviewKeys
{
    public static function customer(Customer|int $customer): string
    {
        return 'c:'.($customer instanceof Customer ? $customer->id : $customer);
    }

    public static function email(?string $email): ?string
    {
        $normalized = EmailNormalizer::normalize($email);

        return $normalized === null ? null : 'e:'.self::hash($normalized);
    }

    public static function phone(?string $phone): ?string
    {
        $normalized = $phone === null ? null : PhoneVerificationService::canonical($phone);

        return $normalized === null ? null : 'p:'.self::hash($normalized);
    }

    /** RV-27: the refusal of a guest who is reached in Telegram only. */
    public static function telegram(int $telegramUserId): string
    {
        return 't:'.self::hash((string) $telegramUserId);
    }

    private static function hash(string $value): string
    {
        return hash_hmac('sha256', $value, (string) config('app.key'));
    }
}
