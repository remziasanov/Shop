<?php

declare(strict_types=1);

namespace App\Services\Notifications\Messages;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\ReturnState;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\OrderStatusHistory;
use App\Settings\OrderDeskSettings;
use App\Settings\WarehouseSettings;
use App\Support\Money;

/**
 * The work chat message about a new request (NT-02) with the channel, the current status (TS-01) and, once a staff
 * member acted, the line «Подтвердил Иванов 14:32» (TS-03). The text is the same for the first send and every redraw.
 */
final class NewRequestMessage extends OrderMessage
{
    public function render(Order $order): string
    {
        return $this->compose($order, 'notifications.telegram.new', withStatus: true, doneLine: $this->doneLine($order), paymentLine: $this->paymentLine($order), returnLine: $this->returnLine($order));
    }

    /** RT-21: only while returns are on and a return is posted. */
    private function returnLine(Order $order): ?string
    {
        if (! app(WarehouseSettings::class)->returns_enabled || $order->return_state === ReturnState::None) {
            return null;
        }

        return __('returns.staff_line.'.$order->return_state->value, ['amount' => Money::format(Money::fromRubles($order->returned_amount))]);
    }

    /**
     * PS-09: «оплачен · Иванов 14:32», while the «Оплачен» button is switched on and something was marked.
     */
    private function paymentLine(Order $order): ?string
    {
        $desk = app(OrderDeskSettings::class);

        if (! $desk->payments_enabled || ! $desk->payment_telegram_button || $order->payment_status === PaymentStatus::Unpaid) {
            return null;
        }

        $last = OrderPayment::query()->where('order_id', $order->id)->whereNull('voided_at')->with('user:id,name')->orderByDesc('id')->first();
        $status = mb_strtolower($order->payment_status->label());

        return $last === null || $last->user === null
            ? $status
            : $status.' · '.$last->user->name.' '.$last->created_at?->format('H:i');
    }

    /**
     * Who made the last change by hand and when; null while the request is untouched.
     */
    private function doneLine(Order $order): ?string
    {
        /** @var OrderStatusHistory|null $last */
        $last = OrderStatusHistory::query()
            ->where('order_id', $order->id)
            ->whereNotNull('user_id')
            ->with('user:id,name')
            ->orderByDesc('id')
            ->first();

        if ($last === null || $last->user === null) {
            return null;
        }

        $key = $last->from_status === $last->to_status ? 'extended' : $this->verbKey($last->to_status);

        return __('telegram_staff.done_by.'.$key).' '.$last->user->name.' '.$last->created_at->format('H:i');
    }

    private function verbKey(OrderStatus $status): string
    {
        return trans()->has('telegram_staff.done_by.'.$status->value) ? $status->value : 'default';
    }
}
