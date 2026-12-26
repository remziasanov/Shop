<?php

declare(strict_types=1);

namespace App\Services\Certificates;

use App\Enums\CertificateRefundMode;

/**
 * GC-22, D-346: how the amount of a return is divided between the certificate and money. Pure arithmetic in kopecks.
 *
 * `$certificate` is what the order is paid with the certificate now, `$left` what the order still costs before this
 * return (total less the earlier returns). The part on the certificate lies between {@see bounds()}: never more than the
 * return or than the certificate paid, never so little that money would give back what the certificate paid.
 */
final class CertificateSplit
{
    /**
     * @return array{int, int} the smallest and the largest part on the certificate
     */
    public static function bounds(int $refund, int $certificate, int $left): array
    {
        $max = max(0, min($refund, $certificate));

        return [min($max, max(0, $certificate - ($left - $refund))), $max];
    }

    /**
     * The calculated part on the certificate.
     *
     * @param  bool  $full  the order is returned in full after this return
     */
    public static function propose(CertificateRefundMode $mode, int $refund, int $certificate, int $left, bool $full): int
    {
        [$min, $max] = self::bounds($refund, $certificate, $left);

        $part = match ($mode) {
            CertificateRefundMode::CertificateFirst => $max,
            CertificateRefundMode::MoneyFirst => $min,
            // floor(refund × certificate / left); the last return takes all that is left on the certificate.
            CertificateRefundMode::Proportional => $full || $left <= 0 ? $max : (int) bcdiv(bcmul((string) $refund, (string) $certificate, 0), (string) $left, 0),
        };

        return max($min, min($max, $part));
    }
}
