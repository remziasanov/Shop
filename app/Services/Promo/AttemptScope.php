<?php

declare(strict_types=1);

namespace App\Services\Promo;

/**
 * What {@see PromoAttemptGuard} counts: the prefix of its cache keys and its limits (PM-14; GC-11, D-343).
 */
final readonly class AttemptScope
{
    /** GC-11: this many failed certificate codes an hour over the whole site is worth a warning. */
    public const SITE_WARNING = 200;

    private function __construct(
        public string $prefix,
        public ?int $perMinute,
        public int $perHour,
        public ?int $failuresBeforePause,
        public int $pauseSeconds,
        public string $messageKey,
        public bool $sessionOnly = false,
        public bool $countsSiteWide = false,
    ) {}

    public static function promo(): self
    {
        return new self('promo-attempt', PromoAttemptGuard::PER_MINUTE, PromoAttemptGuard::PER_HOUR, PromoAttemptGuard::FAILURES_BEFORE_PAUSE, PromoAttemptGuard::PAUSE_SECONDS, 'promo.messages.throttled');
    }

    /** The checkout box and the balance page share these counters. */
    public static function certificate(): self
    {
        return new self('certificate-attempt', 5, 20, 3, 60, 'certificates.messages.throttled', countsSiteWide: true);
    }

    /** A staff member in the admin panel: 20 attempts an hour (pass the user id as the session id). */
    public static function certificateStaff(): self
    {
        return new self('certificate-staff', null, 20, null, 0, 'certificates.messages.throttled', sessionOnly: true);
    }
}
