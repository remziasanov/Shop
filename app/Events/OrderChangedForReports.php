<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Order;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * RP-07: a change that moves the sales figures of the day of a request and is not announced by OrderCreated,
 * OrderStatusChanged or OrderItemsChanged: deletion and restoring (model events), an order made from an inquiry or by
 * hand, a payment operation, a change of the responsible manager. Dispatched after commit. The listener that marks the
 * day (`order->created_at`) belongs to the reports.
 */
final class OrderChangedForReports
{
    use Dispatchable;

    public function __construct(public readonly Order $order) {}
}
