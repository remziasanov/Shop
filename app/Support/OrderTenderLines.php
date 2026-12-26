<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\GiftCertificate;
use App\Models\Order;

/**
 * GC-16: the lines after the total of an order paid (partly) with a certificate: «Оплачено сертификатом ••••7KQ2» and
 * «К оплате». One place for the pages, the letters, the documents and the messages. An order without one has none and
 * nothing is read.
 */
final class OrderTenderLines
{
    /**
     * @return list<array{label: string, value: string}> `value` is already formatted
     */
    public static function for(Order $order): array
    {
        $paid = Money::fromRubles($order->certificate_amount ?? '0');

        if ($paid <= 0 || $order->gift_certificate_id === null) {
            return [];
        }

        return [
            ['label' => __('certificates.tender.paid', ['code' => self::certificate($order)?->maskedCode() ?? '']), 'value' => '−'.Money::format($paid)],
            ['label' => __('certificates.tender.due'), 'value' => Money::format(self::due($order))],
        ];
    }

    /** What is to be paid in money (D-341): the total less the returns and the certificate, kopecks. */
    public static function due(Order $order): int
    {
        return max(0, Money::fromRubles((string) $order->total) - Money::fromRubles($order->returned_amount ?? '0') - Money::fromRubles($order->certificate_amount ?? '0'));
    }

    /** The certificate of the order (one query unless loaded); null without one. */
    public static function certificate(Order $order): ?GiftCertificate
    {
        return $order->gift_certificate_id === null ? null : $order->giftCertificate;
    }
}
