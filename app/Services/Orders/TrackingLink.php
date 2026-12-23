<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Models\Order;
use App\Settings\OrderDeskSettings;

/**
 * The only place that builds a tracking address (TR-03): the template of the service with the number percent-encoded,
 * else the address typed in for a service without a template, else none. Only https addresses come out. No request to a
 * delivery service is made. Views escape the result like any other value.
 */
final class TrackingLink
{
    public function __construct(private readonly ShippingCarriers $carriers, private readonly OrderDeskSettings $desk) {}

    public function for(Order $order): ?string
    {
        if (! $this->desk->tracking_enabled || blank($order->tracking_number)) {
            return null;
        }

        $template = $this->carriers->find($order->shipping_carrier)['url_template'] ?? null;

        if (filled($template)) {
            return $this->fill((string) $template, (string) $order->tracking_number);
        }

        return filled($order->tracking_url) && ShippingCarriers::isSafeUrl((string) $order->tracking_url) ? $order->tracking_url : null;
    }

    public function fill(string $template, string $number): ?string
    {
        return ShippingCarriers::templateError($template) === null
            ? str_replace(ShippingCarriers::PLACEHOLDER, rawurlencode($number), $template)
            : null;
    }

    /**
     * The «Доставка» block of the cabinet, the mails and the messages (TR-06, TR-07); null when there is nothing to show.
     *
     * @return array{carrier: string|null, number: string, url: string|null}|null
     */
    public function block(Order $order): ?array
    {
        if (! $this->desk->tracking_enabled || blank($order->tracking_number)) {
            return null;
        }

        return ['carrier' => $order->shipping_carrier_name, 'number' => (string) $order->tracking_number, 'url' => $this->for($order)];
    }
}
