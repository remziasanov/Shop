<?php

declare(strict_types=1);

namespace App\Services\Export;

use App\Enums\OrderType;
use App\Enums\ShipmentState;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Bundles\BundleFeatures;
use App\Services\Certificates\CertificateFeatures;
use App\Services\Delivery\DeliveryFeatures;
use App\Services\Discounts\AutoDiscounts;
use App\Services\Loyalty\LoyaltyFeatures;
use App\Services\Orders\OrderQuery;
use App\Settings\OrderDeskSettings;
use App\Settings\WarehouseSettings;
use App\Support\Money;
use App\Support\OrderTenderLines;
use Illuminate\Database\Eloquent\Builder;

/**
 * Request export to .xlsx (EX-02): one row per item, with the order data repeated on every row.
 * The set of orders is described by a serializable parameter array, see {@see OrderQuery}, so the same
 * export can run in the request or in the queue.
 *
 * @phpstan-import-type Params from OrderQuery
 */
final class OrdersExporter
{
    public const CHUNK = 200;

    /**
     * @param  Params  $params
     * @return Builder<Order>
     */
    public function query(array $params): Builder
    {
        return OrderQuery::apply(Order::query(), $params);
    }

    /**
     * Number of rows the file will have: items of the matching orders (an order without items takes one row).
     *
     * @param  Params  $params
     */
    public function count(array $params): int
    {
        $ids = $this->query($params)->select('orders.id');

        return OrderItem::query()->whereIn('order_id', $ids)->count()
            + $this->query($params)->whereDoesntHave('items')->count();
    }

    /**
     * Write the file and return the number of rows.
     *
     * @param  Params  $params
     */
    public function export(array $params, string $path): int
    {
        $book = new XlsxBook($path);
        $rows = 0;

        try {
            $book->sheet(__('admin_orders.export.sheet'), [1 => 12, 2 => 10, 3 => 22, 4 => 17, 5 => 26, 6 => 18, 7 => 26, 8 => 24, 9 => 36, 10 => 22, 11 => 16, 12 => 44, 17 => 44]);
            // NF-81, DO-12: «Создал» and «Откуда заказ» are appended only while manual orders are on.
            $desk = app(OrderDeskSettings::class);
            $manual = $desk->manual_order_enabled;
            // PS-10, TR-07: the columns of a feature only while it is on.
            $payments = $desk->payments_enabled;
            $tracking = $desk->tracking_enabled;
            // RP-12: «Менеджер» only with the responsible manager interface.
            $managers = $desk->manager_field_enabled;
            // DS-22: the automatic discount columns while the feature is on, or when the export holds such an order.
            $discounts = app(AutoDiscounts::class)->enabled() || $this->query($params)->where('orders.auto_discount', '>', 0)->exists();
            // SH-10: the figures of the shipment, only while shipments or tracking are on.
            $features = app(DeliveryFeatures::class);
            $shipments = $features->shipments() || $features->tracking();
            // RT-23: only while returns are on.
            $returns = app(WarehouseSettings::class)->returns_enabled;
            // BN-45: «Состав комплекта» only while bundles are on.
            $bundles = app(BundleFeatures::class)->enabled();
            // GC-34: «Оплачено сертификатом» and «К оплате» only while certificates are on.
            $certificates = app(CertificateFeatures::class)->enabled();
            // LP-33: the points columns only while points are on.
            $points = app(LoyaltyFeatures::class)->enabled();
            $book->header(array_map(
                fn (string $key): string => __('admin_orders.export.columns.'.$key),
                ['number', 'type', 'status', 'created_at', 'customer_name', 'phone', 'email', 'delivery', 'address', 'payment', 'sku', 'item_name', 'price', 'qty', 'line_total', 'order_total', 'comment', 'channel', 'customer_id', 'source', 'medium', 'campaign',
                    ...($manual ? ['created_by', 'manual_source'] : []),
                    ...($payments ? ['payment_status', 'paid_amount', 'paid_at'] : []),
                    ...($tracking ? ['shipping_carrier', 'tracking_number'] : []),
                    ...($managers ? ['manager'] : []),
                    ...($discounts ? ['auto_discount_order', 'auto_discount_item', 'discount_rules'] : []),
                    ...($returns ? ['returned_qty', 'returned_amount', 'return_state'] : []),
                    ...($shipments ? ['carrier_cost', 'delivery_state'] : []),
                    ...($bundles ? ['bundle_parts'] : []),
                    ...($certificates ? ['certificate_amount', 'to_pay'] : []),
                    ...($points ? ['points_paid', 'points_accrued'] : [])],
            ));

            $this->query($params)
                ->with(['items', ...($bundles ? ['items.components'] : []), ...($manual ? ['createdBy'] : []), ...($managers ? ['manager'] : []), ...($discounts ? ['discounts'] : []), ...($shipments ? ['shipments'] : [])])
                ->chunkById(self::CHUNK, function ($orders) use ($book, &$rows, $manual, $payments, $tracking, $managers, $discounts, $returns, $shipments, $bundles, $certificates, $points): void {
                    foreach ($orders as $order) {
                        if ($order->items->isEmpty()) {
                            $book->row([...$this->row($order, null, $manual, $payments, $tracking, $managers, $discounts, $returns, $shipments), ...($bundles ? [null] : []), ...($certificates ? self::certificateCells($order) : []), ...($points ? self::pointsCells($order) : [])]);
                            $rows++;

                            continue;
                        }

                        foreach ($order->items as $item) {
                            $book->row([
                                ...$this->row($order, $item, $manual, $payments, $tracking, $managers, $discounts, $returns, $shipments),
                                ...($bundles ? [$item->is_bundle ? CustomerOrdersExporter::safeText(implode('; ', $order->partLines($item))) : null] : []),
                                ...($certificates ? self::certificateCells($order) : []),
                                ...($points ? self::pointsCells($order) : []),
                            ]);
                            $rows++;
                        }
                    }
                }, 'orders.id', 'id');
        } finally {
            $book->close();
        }

        return $rows;
    }

    /**
     * @return list<string|int|float|bool|null>
     */
    private function row(Order $order, ?OrderItem $item, bool $manual, bool $payments, bool $tracking, bool $managers, bool $discounts, bool $returns, bool $shipments): array
    {
        $marked = $order->type !== OrderType::Inquiry;

        return [
            $order->number,
            $order->type->label(),
            $order->status->label($order->type),
            $order->created_at?->format('d.m.Y H:i'),
            $order->customer_name,
            $order->customer_phone,
            $order->customer_email,
            $order->delivery_method,
            $order->delivery_address,
            $order->payment_method,
            $item?->sku,
            $item?->name,
            self::number($item?->price),
            $item?->qty,
            self::number($item?->total),
            self::number($order->total),
            $order->customer_comment,
            // TM-14: where the request came from.
            $order->channel->label(),
            // EX-02: the customer account id, empty for a guest.
            $order->customer_id,
            // AN-18: the traffic source of the first visit.
            $order->utm_source,
            $order->utm_medium,
            $order->utm_campaign,
            // DO-12: who entered a manual order and where it came from, empty for the storefront.
            ...($manual ? [$order->createdBy?->name, $order->manual_source] : []),
            ...($payments ? ($marked ? [$order->payment_status->label(), self::number($order->paid_amount), $order->paid_at?->format('d.m.Y H:i')] : [null, null, null]) : []),
            ...($tracking ? [$order->shipping_carrier_name, $order->tracking_number] : []),
            ...($managers ? [$order->manager?->name] : []),
            ...($discounts ? [
                self::number($order->auto_discount),
                self::number($item?->auto_discount),
                $order->discounts->where('amount', '>', 0)->pluck('name')->implode(', '),
            ] : []),
            ...($returns ? [$item?->returned_qty, self::number($order->returned_amount), $order->return_state->label()] : []),
            ...($shipments ? self::shipmentCells($order) : []),
        ];
    }

    /** @return array{0: float|null, 1: int} */
    private static function pointsCells(Order $order): array
    {
        return [self::number($order->points_discount), (int) $order->points_accrued];
    }

    /** @return array{0: float|null, 1: float|null} */
    private static function certificateCells(Order $order): array
    {
        return [self::number($order->certificate_amount), self::number(Money::toRubles(OrderTenderLines::due($order)))];
    }

    /** @return array{0: float|null, 1: string|null} */
    private static function shipmentCells(Order $order): array
    {
        $shipment = $order->shipments->where('state', '!=', ShipmentState::Cancelled)->sortByDesc('id')->first();

        return [self::number($shipment?->carrier_cost), $shipment?->delivery_state?->label()];
    }

    private static function number(?string $value): ?float
    {
        return $value === null || $value === '' ? null : (float) $value;
    }
}
