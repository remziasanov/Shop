<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Mail\ShipmentStatusMail;
use App\Models\Order;
use App\Services\Delivery\DeliveryFeatures;
use App\Services\Notifications\MailDeliveryException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/** TK-10: «ждёт в пункте выдачи» or «передан курьеру» to the buyer. */
class SendShipmentMail implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(
        public readonly int $orderId,
        public readonly bool $arrived,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(DeliveryFeatures $features): void
    {
        if (! $features->tracking()) {
            return;
        }

        $order = Order::query()->find($this->orderId);

        if ($order !== null && filled($order->customer_email)) {
            Mail::to((string) $order->customer_email)->send(new ShipmentStatusMail($order, $this->arrived));
        }
    }

    public function failed(Throwable $e): void
    {
        Log::warning('Shipment email failed', ['order_id' => $this->orderId, 'exception' => $e::class, 'message' => MailDeliveryException::mask($e->getMessage())]);
    }
}
