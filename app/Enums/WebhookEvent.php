<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * WH-03: the events a webhook address may receive.
 */
enum WebhookEvent: string
{
    case OrderCreated = 'order.created';
    case OrderStatusChanged = 'order.status_changed';
    case OrderUpdated = 'order.updated';
    case StockChanged = 'stock.changed';
    case Ping = 'ping';
    case AutomationFired = 'automation.fired';
}
