<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Enums\MarketingMessageStatus;
use App\Enums\OrderType;
use App\Models\MarketingMessage;
use App\Models\Order;
use App\Settings\ReengagementSettings;

/**
 * ML-10: «Заказы после сообщения»: the first order or reservation of the customer within `attribution_days` after a
 * sent message. Run hourly by `shop:reengage`.
 */
final class MessageAttribution
{
    public const BATCH = 200;

    /** @return int messages that got an order */
    public function run(?float $deadline = null): int
    {
        $days = max(1, app(ReengagementSettings::class)->attribution_days);
        $done = 0;
        $lastId = 0;

        do {
            $messages = MarketingMessage::query()
                ->where('status', MarketingMessageStatus::Sent->value)
                ->whereNull('order_id')
                ->where('sent_at', '>', now()->subDays($days + 1))
                ->where('id', '>', $lastId)
                ->orderBy('id')
                ->limit(self::BATCH)
                ->get(['id', 'customer_id', 'sent_at']);

            if ($messages->isEmpty()) {
                break;
            }

            $orders = Order::query()
                ->whereIn('customer_id', $messages->pluck('customer_id')->unique()->all())
                ->whereIn('type', [OrderType::Order->value, OrderType::Reservation->value])
                ->where('created_at', '>=', $messages->min('sent_at'))
                ->orderBy('created_at')->orderBy('id')
                ->get(['id', 'customer_id', 'created_at'])
                ->groupBy('customer_id');

            foreach ($messages as $message) {
                $lastId = $message->id;
                $sentAt = $message->sent_at;

                if ($sentAt === null) {
                    continue;
                }

                $order = $orders->get($message->customer_id)?->first(
                    fn (Order $order): bool => $order->created_at !== null && $order->created_at->greaterThanOrEqualTo($sentAt)
                        && $order->created_at->lessThanOrEqualTo($sentAt->copy()->addDays($days)),
                );

                if ($order !== null) {
                    MarketingMessage::query()->whereKey($message->id)->update(['order_id' => $order->id]);
                    $done++;
                }
            }
        } while ($messages->count() === self::BATCH && ($deadline === null || microtime(true) < $deadline));

        return $done;
    }
}
