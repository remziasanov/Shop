<?php

declare(strict_types=1);

require_once __DIR__.'/order_edit.php';

use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\User;
use App\Services\Orders\PaymentData;
use App\Services\Orders\PaymentLedger;
use App\Settings\OrderDeskSettings;

/**
 * @param  array<string, mixed>  $values
 */
function desk(array $values): OrderDeskSettings
{
    $settings = app(OrderDeskSettings::class);

    foreach ($values as $key => $value) {
        $settings->{$key} = $value;
    }

    $settings->save();

    return $settings;
}

/**
 * «Отметка оплаты» on.
 *
 * @param  array<string, mixed>  $values
 */
function payments(array $values = []): OrderDeskSettings
{
    return desk(['payments_enabled' => true, ...$values]);
}

/** An order of one position worth `$rubles`, stock applied. */
function paidOrder(string $rubles = '1000.00', array $attributes = []): Order
{
    return editableOrder([[sellable(['base_price' => $rubles]), 1]], attributes: $attributes);
}

function ledger(): PaymentLedger
{
    return app(PaymentLedger::class);
}

/** A payment of `$rubles` by the given (or a new admin) staff member. */
function pay(Order $order, int $rubles, ?User $actor = null, bool $overpay = false): OrderPayment
{
    return ledger()->recordPayment($order->id, (int) $order->refresh()->version, new PaymentData($rubles * 100, allowOverpayment: $overpay), $actor ?? editAdmin());
}

function refundOf(Order $order, int $rubles, ?User $actor = null, string $comment = 'Возврат товара'): OrderPayment
{
    return ledger()->refund($order->id, (int) $order->refresh()->version, new PaymentData($rubles * 100, comment: $comment), $actor ?? editAdmin());
}

function voidOf(Order $order, OrderPayment $payment, string $reason = 'Ошибка ввода', ?User $actor = null): OrderPayment
{
    return ledger()->void($order->id, (int) $order->refresh()->version, $payment->id, $reason, $actor ?? editAdmin());
}
