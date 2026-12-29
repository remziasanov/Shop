<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\OrderCreated;
use App\Events\OrderItemsChanged;
use App\Events\OrderStatusChanged;
use App\Services\Automation\AutomationDispatcher;

/**
 * AR-05: the events of a request reach the rules. The dispatcher costs nothing while no rule listens and never fails
 * the change itself.
 */
final class DispatchAutomationRules
{
    public function __construct(private readonly AutomationDispatcher $dispatcher) {}

    public function onOrderChange(OrderCreated|OrderStatusChanged|OrderItemsChanged $event): void
    {
        match (true) {
            $event instanceof OrderCreated => $this->dispatcher->orderCreated($event->order),
            // The quiet steps of creating a request are told by its creation (DO-10).
            $event instanceof OrderStatusChanged => $event->quiet ? null : $this->dispatcher->statusChanged($event->order, $event->to),
            default => $this->dispatcher->orderChanged($event->order),
        };
    }
}
