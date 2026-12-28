<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * AR-03: the event a rule listens to.
 */
enum AutomationTrigger: string
{
    case OrderCreated = 'order_created';
    case OrderStatusChanged = 'order_status_changed';
    case OrderTotalReached = 'order_total_reached';
    case LowStock = 'low_stock';
    case WholesaleCustomer = 'wholesale_customer';
}
