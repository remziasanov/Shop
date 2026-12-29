<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * WH-02: the state of one webhook message.
 */
enum WebhookDeliveryStatus: string
{
    case Pending = 'pending';
    case Sent = 'sent';
    case Failed = 'failed';
    case Dead = 'dead';
    case Cancelled = 'cancelled';
}
