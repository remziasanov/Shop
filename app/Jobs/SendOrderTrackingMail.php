<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\OrderChangeKind;
use App\Mail\OrderTrackingCustomerMail;
use App\Models\Order;
use App\Models\OrderChange;
use App\Services\Notifications\MailDeliveryException;
use App\Settings\OrderDeskSettings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * «Трек-номер отправления» to the customer (TR-06). A number that was changed again or erased while the job waited is
 * not mailed, nor is anything after tracking was switched off; the payload holds a hash, not the number. One mail per
 * number of an order: a sent one is marked in the change log (not shown in the timeline), so A → B → A mails A once.
 */
class SendOrderTrackingMail implements ShouldQueue
{
    use Queueable;

    /** The `order_changes` field of the mark; its value is the hash of the mailed number. */
    public const MARK_FIELD = 'tracking_mailed';

    public int $tries = 3;

    public int $timeout = 30;

    public readonly string $numberHash;

    public function __construct(public readonly int $orderId, string $number)
    {
        $this->numberHash = hash('sha256', $number);
        $this->afterCommit();
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(OrderDeskSettings $desk): void
    {
        if (! $desk->tracking_enabled) {
            return;
        }

        $order = Order::query()->find($this->orderId);

        if ($order === null || blank($order->customer_email) || blank($order->tracking_number)
            || hash('sha256', (string) $order->tracking_number) !== $this->numberHash) {
            return;
        }

        $mark = ['order_id' => $order->id, 'field' => self::MARK_FIELD, 'new_value' => $this->numberHash];

        if (OrderChange::query()->where($mark)->exists()) {
            return;
        }

        Mail::to((string) $order->customer_email)->send(new OrderTrackingCustomerMail($order));

        // Written after the send, so a failed attempt is retried.
        OrderChange::query()->create($mark + [
            'batch_uuid' => (string) Str::uuid(),
            'kind' => OrderChangeKind::Delivery,
            'created_at' => now(),
        ]);
    }

    public function failed(Throwable $e): void
    {
        Log::warning('Order tracking email failed', [
            'order_id' => $this->orderId,
            'exception' => $e::class,
            'message' => MailDeliveryException::mask($e->getMessage()),
        ]);
    }
}
