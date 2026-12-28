<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Enums\WebhookEvent;
use App\Events\OrderChangedForReports;
use App\Events\OrderCreated;
use App\Events\OrderItemsChanged;
use App\Events\OrderStatusChanged;
use App\Models\Order;
use App\Services\Integrations\Webhooks\OrderWebhooks;
use App\Services\Integrations\Webhooks\WebhookFeatures;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * WH-03: the events of a request become webhook messages after the commit. A failure never fails the change itself.
 * Costs nothing while webhooks are off.
 */
final class PublishOrderWebhooks
{
    public function __construct(private readonly WebhookFeatures $features) {}

    public function onOrderChange(OrderCreated|OrderStatusChanged|OrderItemsChanged|OrderChangedForReports $event): void
    {
        try {
            if (! $this->features->enabled()) {
                return;
            }

            // The quiet steps of creating an order are told by `order.created` (DO-10).
            if ($event instanceof OrderStatusChanged && $event->quiet) {
                return;
            }

            $kind = match (true) {
                $event instanceof OrderCreated => WebhookEvent::OrderCreated,
                $event instanceof OrderStatusChanged => WebhookEvent::OrderStatusChanged,
                default => WebhookEvent::OrderUpdated,
            };

            $this->publish($kind, $event->order, $event instanceof OrderStatusChanged ? ['previous_status' => $event->from->value] : []);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function publish(WebhookEvent $event, Order $order, array $extra): void
    {
        DB::afterCommit(static function () use ($event, $order, $extra): void {
            try {
                app(OrderWebhooks::class)->publish($event, $order, $extra);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }
}
