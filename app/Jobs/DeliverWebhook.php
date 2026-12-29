<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Integrations\Webhooks\WebhookDeliverer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * WH-07: one attempt of one message. The queue never retries it: the schedule of the message does. Carries the id only.
 */
class DeliverWebhook implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 20;

    public function __construct(public readonly int $deliveryId) {}

    public function handle(WebhookDeliverer $deliverer): void
    {
        $deliverer->deliver($this->deliveryId);
    }
}
