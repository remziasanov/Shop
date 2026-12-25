<?php

declare(strict_types=1);

namespace App\Services\Returns;

use App\Models\OrderPayment;
use App\Models\OrderReturn;
use App\Support\Money;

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
