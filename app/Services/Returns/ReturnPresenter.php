<?php

declare(strict_types=1);

namespace App\Services\Returns;

use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\OrderReturn;
use App\Support\Money;
use App\Support\OrderTenderLines;

/**
 * Display helpers of returns shared by the admin pages, the export and the cabinet. No query of its own when the
 * relations are loaded.
 */
final class ReturnPresenter
{
    public static function money(string $value): string
    {
        return Money::format(Money::fromRubles($value));
    }

    /**
     * GC-23: «На сертификат ••••7KQ2: N ₽» and «Деньгами: N ₽» of a return that puts money back on a certificate;
     * nothing (and no query) for any other.
     *
     * @return list<string>
     */
    public static function tenderLines(Order $order, OrderReturn $return, ?int $certificatePart = null): array
    {
        $part = $certificatePart ?? Money::fromRubles($return->certificate_refund ?? '0');

        if ($part <= 0) {
            return [];
        }

        return [
            __('returns.tender.certificate', ['code' => OrderTenderLines::certificate($order)?->maskedCode() ?? '', 'amount' => Money::format($part)]),
            __('returns.tender.money', ['amount' => Money::format(max(0, Money::fromRubles($return->refund_amount) - $part))]),
        ];
    }

    /** RT-13: «возвращены N ₽, дата» or «не возвращены»; nothing to say for a return that is not posted. */
    public static function refundState(OrderReturn $return, ?OrderPayment $payment = null): string
    {
        $payment ??= $return->refundPayment;

        if ($payment === null || $payment->voided_at !== null) {
            return __('returns.money.not_returned');
        }

        return __('returns.money.returned', ['amount' => self::money($payment->amount), 'date' => $payment->paid_at->format('d.m.Y')]);
    }
}
