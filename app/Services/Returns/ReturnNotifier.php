<?php

declare(strict_types=1);

namespace App\Services\Returns;

use App\Jobs\SendOrderReturnMail;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Services\Customers\CustomerNotificationService;
use App\Services\Telegram\CustomerTelegramNotifier;
use Throwable;

/**
 * RT-19: tells the buyer about a posted return, once per return and only when the caller asked for it: the e-mail (by
 * the queue), Telegram (its own switch) and the cabinet. The reason and the staff comment never go out; cancelling a
 * return sends nothing.
 */
final class ReturnNotifier
{
    public function __construct(
        private readonly CustomerNotificationService $cabinet,
        private readonly CustomerTelegramNotifier $telegram,
    ) {}

    public function announce(OrderReturn $return): void
    {
        $order = Order::query()->find($return->order_id);

        if ($order === null) {
            return;
        }

        foreach ([
            function () use ($order, $return): void {
                if (filled($order->customer_email)) {
                    SendOrderReturnMail::dispatch($return->id);
                }
            },
            fn () => $this->cabinet->notifyReturn($order, $return),
            fn () => $this->telegram->orderReturned($order, $return),
        ] as $channel) {
            try {
                $channel();
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
