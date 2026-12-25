<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Enums\MarketingChannel;
use App\Enums\MarketingMessageStatus;
use App\Enums\OrderType;
use App\Models\MarketingMessage;
use App\Models\Order;
use App\Settings\ReengagementSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * ML-10: «Заказы после сообщения»: the first order or reservation of the customer within `attribution_days` after a
 * sent message. Run hourly by `shop:reengage`.
 */
final class MessageAttribution
{
    public const BATCH = 200;

    /**
     * The scan is a range of the index (channel, sent_at): only the rows sent within the window are read, oldest first,
     * whatever the size of the log.
     *
     * @return int messages that got an order
     */
    public function run(?float $deadline = null): int
    {
        $days = max(1, app(ReengagementSettings::class)->attribution_days);
        $done = 0;

        foreach (MarketingChannel::cases() as $channel) {
            $after = now()->subDays($days + 1)->toDateTimeString();
            $lastId = null;

            do {
                $messages = MarketingMessage::query()
                    ->where('channel', $channel->value)
                    // Keyset on (sent_at, id); the first page starts after the window.
                    ->where('sent_at', $lastId === null ? '>' : '>=', $after)
                    ->when($lastId !== null, fn (Builder $query) => $query->where(fn (Builder $query) => $query
                        ->where('sent_at', '>', $after)->orWhere('id', '>', $lastId)))
                    ->where('status', MarketingMessageStatus::Sent->value)
                    ->whereNull('order_id')
                    ->orderBy('sent_at')->orderBy('id')
                    ->limit(self::BATCH)
                    ->get(['id', 'customer_id', 'sent_at']);

                $last = $messages->last();

                if ($last === null || $last->sent_at === null) {
                    break;
                }

                $after = $last->sent_at->toDateTimeString();
                $lastId = $last->id;
                $done += $this->link($messages, $days);
            } while ($messages->count() === self::BATCH && ($deadline === null || microtime(true) < $deadline));
        }

        return $done;
    }

    /**
     * @param  Collection<int, MarketingMessage>  $messages
     */
    private function link(Collection $messages, int $days): int
    {
        $orders = Order::query()
            ->whereIn('customer_id', $messages->pluck('customer_id')->unique()->all())
            ->whereIn('type', [OrderType::Order->value, OrderType::Reservation->value])
            ->where('created_at', '>=', $messages->min('sent_at'))
            ->orderBy('created_at')->orderBy('id')
            ->get(['id', 'customer_id', 'created_at'])
            ->groupBy('customer_id');
        $done = 0;

        foreach ($messages as $message) {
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

        return $done;
    }
}
