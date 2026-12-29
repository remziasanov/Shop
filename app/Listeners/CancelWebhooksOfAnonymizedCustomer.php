<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\CustomerAnonymizing;
use App\Services\Integrations\Webhooks\WebhookMaintenance;

/**
 * WH-12, CA-17: messages about the orders of an anonymized customer that were not sent yet are cancelled and erased.
 */
final class CancelWebhooksOfAnonymizedCustomer
{
    public function __construct(private readonly WebhookMaintenance $maintenance) {}

    public function onAnonymizing(CustomerAnonymizing $event): void
    {
        $this->maintenance->forgetCustomer((int) $event->customer->getKey());
    }
}
