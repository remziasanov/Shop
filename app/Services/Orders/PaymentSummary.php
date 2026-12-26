<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Support\Money;

/**
 * The payment figures of a request (PS-03, PS-04, PS-08) in kopecks, read from the summary columns of the order. No
 * query and no rights: who may see them is decided by the caller.
 */
final readonly class PaymentSummary
{
    public function __construct(
        public PaymentStatus $status,
        public int $total,
        public int $paid,
        public int $returned = 0,
        public int $certificate = 0,
    ) {}

    public static function of(Order $order): self
    {
        $returned = Money::fromRubles($order->returned_amount ?? '0');

        $certificate = Money::fromRubles($order->certificate_amount ?? '0');

        return new self(
            $order->payment_status,
            // RT-12, D-341: what is still due in money after the posted returns and the certificate.
            max(0, ($order->total === null ? 0 : Money::fromRubles($order->total)) - $returned - $certificate),
            Money::fromRubles($order->paid_amount ?? '0'),
            $returned,
            $certificate,
        );
    }

    /** What is still to be paid. */
    public function remaining(): int
    {
        return max(0, $this->total - $this->paid);
    }

    public function overpaid(): int
    {
        return $this->total > 0 ? max(0, $this->paid - $this->total) : $this->paid;
    }

    /** PS-03: «Оплата не требуется». */
    public function notRequired(): bool
    {
        return $this->total === 0 && $this->paid === 0 && $this->returned === 0 && $this->certificate === 0;
    }

    /**
     * PS-05: a payment may be recorded in any status of a live order or reservation except `cancelled` and `expired`
     * (those allow a refund and a void only).
     */
    public static function acceptsPayments(Order $order): bool
    {
        return $order->type !== OrderType::Inquiry
            && ! $order->trashed()
            && ! in_array($order->status, [OrderStatus::Cancelled, OrderStatus::Expired], true)
            && self::of($order)->total > 0;
    }
}
