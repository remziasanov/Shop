<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\OrderStatus;
use App\Mail\LowStockDigestMail;
use App\Mail\NewRequestShopMail;
use App\Mail\OrderPlacedCustomerMail;
use App\Mail\OrderStatusChangedCustomerMail;
use App\Models\Order;
use App\Services\Notifications\MailDeliveryException;
use App\Support\PiiMask;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * One email to one recipient (NT-01): retried on its own, independent of the other channels.
 */
class SendMailNotification implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const CUSTOMER_PLACED = 'customer_placed';

    public const CUSTOMER_STATUS = 'customer_status';

    public const SHOP_NEW = 'shop_new';

    /** LS-06: the «low stock» digest to one staff address; not about an order. */
    public const LOW_STOCK = 'low_stock';

    public int $tries = 3;

    public int $timeout = 30;

    /** Seconds a queued or running twin of this job blocks a duplicate (a parent retry must not resend). */
    public int $uniqueFor = 3600;

    /**
     * @param  ?string  $to  recipient of shop emails; customer emails go to the order's address
     * @param  int  $orderId  0 for the digest
     * @param  ?array<string, mixed>  $digest  the content of the «low stock» digest
     */
    public function __construct(
        public readonly int $orderId,
        public readonly string $kind,
        public readonly ?string $to = null,
        public readonly ?string $status = null,
        public readonly ?array $digest = null,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function uniqueId(): string
    {
        return implode(':', ['mail', $this->orderId, $this->kind, $this->to ?? '', $this->status ?? '']);
    }

    public function handle(): void
    {
        if ($this->kind === self::LOW_STOCK) {
            if (filled($this->to) && $this->digest !== null) {
                /** @var array{out_count: int, low_count: int, out: list<array{name: string, variant: string, sku: string, available: int, threshold: int}>, low: list<array{name: string, variant: string, sku: string, available: int, threshold: int}>, url: string} $digest */
                $digest = $this->digest;
                Mail::to($this->to)->send(new LowStockDigestMail($digest));
            }

            return;
        }

        $order = Order::query()->find($this->orderId);

        if ($order === null) {
            return;
        }

        $recipient = $this->kind === self::SHOP_NEW ? $this->to : $order->customer_email;

        if (blank($recipient)) {
            return;
        }

        $mailable = match ($this->kind) {
            self::CUSTOMER_PLACED => new OrderPlacedCustomerMail($order),
            self::SHOP_NEW => new NewRequestShopMail($order),
            self::CUSTOMER_STATUS => new OrderStatusChangedCustomerMail($order, OrderStatus::from((string) $this->status)),
            default => null,
        };

        if ($mailable !== null) {
            Mail::to($recipient)->send($mailable);
        }
    }

    public function failed(Throwable $e): void
    {
        Log::warning('Email notification failed', [
            'order_id' => $this->orderId,
            'kind' => $this->kind,
            'to' => PiiMask::email($this->to),
            'exception' => $e::class,
            'message' => MailDeliveryException::mask($e->getMessage()),
        ]);
    }
}
