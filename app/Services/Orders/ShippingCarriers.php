<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Exceptions\SalesException;
use App\Models\Order;
use App\Settings\OrderDeskSettings;

/**
 * The delivery services of the settings (TR-02, TR-03): lookup, the rules of an address template and of a tracking
 * number, and the columns a form turns into.
 */
final class ShippingCarriers
{
    public const PLACEHOLDER = '{track}';

    public const NUMBER_PATTERN = '/\A[A-Za-z0-9-]{4,64}\z/';

    public function __construct(private readonly OrderDeskSettings $desk) {}

    /**
     * @return array{code: string, name: string, url_template: string|null, active: bool}|null
     */
    public function find(?string $code): ?array
    {
        foreach ($this->desk->shipping_carriers as $carrier) {
            if ($carrier['code'] === $code) {
                return $carrier;
            }
        }

        return null;
    }

    /**
     * The services a form offers: the active ones, and the one the order already has.
     *
     * @return array<string, string> code => name
     */
    public function options(?string $current = null): array
    {
        $options = [];

        foreach ($this->desk->shipping_carriers as $carrier) {
            if ($carrier['active'] || $carrier['code'] === $current) {
                $options[$carrier['code']] = $carrier['name'];
            }
        }

        return $options;
    }

    public function hasTemplate(?string $code): bool
    {
        return filled($this->find($code)['url_template'] ?? null);
    }

    /**
     * TR-03: why a template is not allowed, null when it is. The number may only reach the path, query or fragment.
     */
    public static function templateError(string $template): ?string
    {
        if (preg_match('/[\s"\'<>`]/u', $template) === 1) {
            return __('order_desk.tracking.errors.template_characters');
        }

        if (! str_starts_with($template, 'https://')) {
            return __('order_desk.tracking.errors.template_https');
        }

        if (substr_count($template, self::PLACEHOLDER) !== 1) {
            return __('order_desk.tracking.errors.template_placeholder');
        }

        return preg_match('~\Ahttps://[A-Za-z0-9.\-\x{0400}-\x{04FF}]+(:\d+)?[/?#]~u', $template) === 1
            && strpos($template, self::PLACEHOLDER) > strcspn($template, '/?#', 8) + 8
            ? null
            : __('order_desk.tracking.errors.template_host');
    }

    /** An address typed in by staff: https only, no spaces, quotes or angle brackets. */
    public static function isSafeUrl(string $url): bool
    {
        return mb_strlen($url) <= 500
            && preg_match('/[\s"\'<>`\\\\]/u', $url) === 0
            && preg_match('~\Ahttps://[^/?#@]+([/?#].*)?\z~u', $url) === 1;
    }

    public static function normalizeNumber(string $number): string
    {
        return preg_replace('/[\s\x{00A0}\x{2007}\x{202F}]+/u', '', $number) ?? '';
    }

    /**
     * The order columns of a form (TR-04). A service that was already chosen keeps its name snapshot.
     *
     * @return array{shipping_carrier: string|null, shipping_carrier_name: string|null, tracking_number: string|null, tracking_url: string|null}
     *
     * @throws SalesException
     */
    public function columns(TrackingData $data, Order $order): array
    {
        if ($data->isEmpty()) {
            return ['shipping_carrier' => null, 'shipping_carrier_name' => null, 'tracking_number' => null, 'tracking_url' => null];
        }

        $code = trim((string) $data->carrier);
        $number = self::normalizeNumber((string) $data->number);

        if ($number === '') {
            throw new SalesException(__('order_desk.tracking.errors.number_required'));
        }

        if (preg_match(self::NUMBER_PATTERN, $number) !== 1) {
            throw new SalesException(__('order_desk.tracking.errors.number_invalid'));
        }

        $carrier = $this->find($code);

        if ($carrier === null || (! $carrier['active'] && $code !== $order->shipping_carrier)) {
            throw new SalesException(__('order_desk.tracking.errors.carrier_required'));
        }

        $url = trim((string) $data->url);

        if (filled($carrier['url_template']) || $url === '') {
            $url = null;
        } elseif (! self::isSafeUrl($url)) {
            throw new SalesException(__('order_desk.tracking.errors.url_invalid'));
        }

        return [
            'shipping_carrier' => $code,
            'shipping_carrier_name' => $code === $order->shipping_carrier && filled($order->shipping_carrier_name) ? $order->shipping_carrier_name : $carrier['name'],
            'tracking_number' => $number,
            'tracking_url' => $url,
        ];
    }
}
