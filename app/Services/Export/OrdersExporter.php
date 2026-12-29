<?php

declare(strict_types=1);

namespace App\Services\Export;

use App\Enums\OrderType;
use App\Enums\ShipmentState;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemComponent;
use App\Services\B2b\Credit\CreditService;
use App\Services\Bundles\BundleFeatures;
use App\Services\Certificates\CertificateFeatures;
use App\Services\Delivery\DeliveryFeatures;
use App\Services\Discounts\AutoDiscounts;
use App\Services\Integrations\Exchange\ExchangeOrdersAmounts;
use App\Services\Loyalty\LoyaltyFeatures;
use App\Services\Orders\OrderQuery;
use App\Services\Pricing\ContractPrices;
use App\Services\Tags\TagFeatures;
use App\Settings\OrderDeskSettings;
use App\Settings\WarehouseSettings;
use App\Support\Money;
use App\Support\OrderTenderLines;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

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

    /** True while the exchange file is written. */
    private bool $textMoney = false;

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
            $flags = $this->flags(
                fn (): bool => $this->query($params)->where('orders.auto_discount', '>', 0)->exists(),
                fn (): bool => OrderItem::query()->whereNotNull('price_list_name')->whereIn('order_id', $this->query($params)->select('orders.id'))->exists(),
                fn (): bool => $this->query($params)->whereNotNull('orders.credit_account_id')->exists(),
            );
            $this->head($book, $flags);
            $this->query($params)
                ->with($this->relations($flags))
                ->chunkById(self::CHUNK, function ($orders) use ($book, &$rows, $flags): void {
                    foreach ($orders as $order) {
                        foreach ($this->orderRows($order, $flags) as $cells) {
                            $book->row($cells);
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
     * The relations {@see writeExchange()} reads.
     *
     * @return list<string>
     */
    public function exchangeRelations(): array
    {
        return [...$this->relations($this->flags(fn (): bool => true, fn (): bool => true, fn (): bool => true)), 'items.components'];
    }

    /**
     * IX-08: the same table for the exchange with the accounting program. Money is text with two decimals, text that
     * looks like a formula gets an apostrophe (NF-177), the data of the buyer stay empty unless allowed (NF-178), a
     * deleted request is one row marked «Удалён», a bundle may be given as its components.
     *
     * @param  iterable<iterable<Order>>  $chunks  with {@see exchangeRelations()}
     */
    public function writeExchange(iterable $chunks, string $path, bool $contacts, bool $bundleParts): int
    {
        $book = new XlsxBook($path);
        $rows = 0;
        $this->textMoney = true;

        try {
            $flags = $this->flags(
                fn (): bool => Order::query()->where('auto_discount', '>', 0)->exists(),
                fn (): bool => OrderItem::query()->whereNotNull('price_list_name')->exists(),
                fn (): bool => Order::query()->whereNotNull('credit_account_id')->exists(),
            );
            $width = $this->head($book, $flags);

            foreach ($chunks as $orders) {
                foreach ($orders as $order) {
                    foreach ($order->trashed() ? [$this->deletedRow($order, $width)] : $this->orderRows($this->forExchange($order, $contacts, $bundleParts), $flags) as $cells) {
                        $book->row(array_map(fn (mixed $value): mixed => is_string($value) ? CustomerOrdersExporter::safeText($value) : $value, $cells));
                        $rows++;
                    }
                }
            }
        } finally {
            $this->textMoney = false;
            $book->close();
        }

        return $rows;
    }

    /**
     * @param  Closure(): bool  $hasDiscounts
     * @param  Closure(): bool  $hasContract
     * @param  Closure(): bool  $hasCredit
     * @return array<string, bool>
     */
    private function flags(Closure $hasDiscounts, Closure $hasContract, Closure $hasCredit): array
    {
        // NF-81, DO-12: «Создал» and «Откуда заказ» are appended only while manual orders are on.
        $desk = app(OrderDeskSettings::class);
        // SH-10: the figures of the shipment, only while shipments or tracking are on.
        $features = app(DeliveryFeatures::class);

        return [
            'manual' => $desk->manual_order_enabled,
            // PS-10, TR-07: the columns of a feature only while it is on.
            'payments' => $desk->payments_enabled,
            'tracking' => $desk->tracking_enabled,
            // RP-12: «Менеджер» only with the responsible manager interface.
            'managers' => $desk->manager_field_enabled,
            // DS-22: the automatic discount columns while the feature is on, or when the export holds such an order.
            'discounts' => app(AutoDiscounts::class)->enabled() || $hasDiscounts(),
            'shipments' => $features->shipments() || $features->tracking(),
            // RT-23: only while returns are on.
            'returns' => app(WarehouseSettings::class)->returns_enabled,
            // BN-45: «Состав комплекта» only while bundles are on.
            'bundles' => app(BundleFeatures::class)->enabled(),
            // GC-34: «Оплачено сертификатом» and «К оплате» only while certificates are on.
            'certificates' => app(CertificateFeatures::class)->enabled(),
            // LP-33: the points columns only while points are on.
            'points' => app(LoyaltyFeatures::class)->enabled(),
            // AR-02: «Метки» only while tags are on.
            'tags' => app(TagFeatures::class)->enabled(),
            // CP-10: «Источник цены» while contract prices are on, or when the export holds a contract line.
            'price_sources' => app(ContractPrices::class)->enabled() || $hasContract(),
            // CR-08: «Отсрочка» and «Оплатить до» while deferred payment is on, or when the export holds such an order.
            'credit' => app(CreditService::class)->enabled() || $hasCredit(),
        ];
    }

    /**
     * @param  array<string, bool>  $flags
     * @return int number of columns
     */
    private function head(XlsxBook $book, array $flags): int
    {
        $book->sheet(__('admin_orders.export.sheet'), [1 => 12, 2 => 10, 3 => 22, 4 => 17, 5 => 26, 6 => 18, 7 => 26, 8 => 24, 9 => 36, 10 => 22, 11 => 16, 12 => 44, 17 => 44]);
        $columns = array_map(
            fn (string $key): string => __('admin_orders.export.columns.'.$key),
            ['number', 'type', 'status', 'created_at', 'customer_name', 'phone', 'email', 'delivery', 'address', 'payment', 'sku', 'item_name', 'price', 'qty', 'line_total', 'order_total', 'comment', 'channel', 'customer_id', 'source', 'medium', 'campaign',
                ...($flags['manual'] ? ['created_by', 'manual_source'] : []),
                ...($flags['payments'] ? ['payment_status', 'paid_amount', 'paid_at'] : []),
                ...($flags['tracking'] ? ['shipping_carrier', 'tracking_number'] : []),
                ...($flags['managers'] ? ['manager'] : []),
                ...($flags['discounts'] ? ['auto_discount_order', 'auto_discount_item', 'discount_rules'] : []),
                ...($flags['returns'] ? ['returned_qty', 'returned_amount', 'return_state'] : []),
                ...($flags['shipments'] ? ['carrier_cost', 'delivery_state'] : []),
                ...($flags['bundles'] ? ['bundle_parts'] : []),
                ...($flags['certificates'] ? ['certificate_amount', 'to_pay'] : []),
                ...($flags['points'] ? ['points_paid', 'points_accrued'] : []),
                ...($flags['tags'] ? ['tags'] : []),
                ...($flags['price_sources'] ? ['price_source'] : []),
                ...($flags['credit'] ? ['credit', 'payment_due_at'] : [])],
        );
        $book->header($columns);

        return count($columns);
    }

    /**
     * @param  array<string, bool>  $flags
     * @return list<string>
     */
    private function relations(array $flags): array
    {
        return ['items', ...($flags['bundles'] ? ['items.components'] : []), ...($flags['manual'] ? ['createdBy'] : []), ...($flags['managers'] ? ['manager'] : []),
            ...($flags['discounts'] ? ['discounts'] : []), ...($flags['shipments'] ? ['shipments'] : []), ...($flags['tags'] ? ['tags'] : [])];
    }

    /**
     * @param  array<string, bool>  $flags
     * @return list<list<mixed>>
     */
    private function orderRows(Order $order, array $flags): array
    {
        $rows = [];

        foreach ($order->items->isEmpty() ? [null] : $order->items as $item) {
            $rows[] = [
                ...$this->row($order, $item, $flags['manual'], $flags['payments'], $flags['tracking'], $flags['managers'], $flags['discounts'], $flags['returns'], $flags['shipments']),
                ...($flags['bundles'] ? [$item !== null && $item->is_bundle ? CustomerOrdersExporter::safeText(implode('; ', $order->partLines($item))) : null] : []),
                ...($flags['certificates'] ? $this->certificateCells($order) : []),
                ...($flags['points'] ? $this->pointsCells($order) : []),
                ...($flags['tags'] ? [CustomerOrdersExporter::safeText($order->tags->pluck('name')->implode(', '))] : []),
                ...($flags['price_sources'] ? [$item === null ? null : CustomerOrdersExporter::safeText((string) $item->priceSourceName())] : []),
                ...($flags['credit'] ? [$order->credit_account_id === null ? null : __('b2b.credit.yes'), $order->payment_due_at?->format('d.m.Y')] : []),
            ];
        }

        return $rows;
    }

    /** @return list<mixed> */
    private function deletedRow(Order $order, int $width): array
    {
        return array_pad([$order->number, $order->type->label(), __('integrations.exchange.orders.deleted'), $order->created_at?->format('d.m.Y H:i')], $width, null);
    }

    /**
     * The request as the exchange may see it. The model is changed in memory and never saved.
     */
    private function forExchange(Order $order, bool $contacts, bool $bundleParts): Order
    {
        // A tracking number never leaves the shop (D-398).
        $order->tracking_number = null;

        if (! $contacts) {
            $order->forceFill(['customer_name' => '', 'customer_phone' => '', 'customer_email' => null, 'delivery_address' => null, 'customer_comment' => null, 'manual_source' => null]);
        }

        if (! $bundleParts) {
            return $order;
        }

        $items = new Collection;

        foreach ($order->items as $item) {
            if (! $item->is_bundle || $item->components->isEmpty()) {
                $items->push($item);

                continue;
            }

            $components = array_values($item->components->all());
            $discounts = app(ExchangeOrdersAmounts::class)->split(Money::fromRubles($item->auto_discount), array_map(fn (OrderItemComponent $part): int => Money::fromRubles($part->amount), $components));

            foreach ($components as $i => $part) {
                $quantity = max(1, $part->qty);
                $amount = Money::fromRubles($part->amount);
                $items->push((new OrderItem)->forceFill([
                    'id' => $item->id,
                    'sku' => $part->sku,
                    'name' => $part->displayName(),
                    'qty' => $part->qty,
                    'price' => Money::toRubles(intdiv(2 * $amount + $quantity, 2 * $quantity)),
                    'total' => $part->amount,
                    'auto_discount' => Money::toRubles($discounts[$i]),
                    'returned_qty' => $part->returned_qty,
                    'is_bundle' => false,
                ]));
            }
        }

        return $order->setRelation('items', $items);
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
            $this->number($item?->price),
            $item?->qty,
            $this->number($item?->total),
            $this->number($order->total),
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
            ...($payments ? ($marked ? [$order->payment_status->label(), $this->number($order->paid_amount), $order->paid_at?->format('d.m.Y H:i')] : [null, null, null]) : []),
            ...($tracking ? [$order->shipping_carrier_name, $order->tracking_number] : []),
            ...($managers ? [$order->manager?->name] : []),
            ...($discounts ? [
                $this->number($order->auto_discount),
                $this->number($item?->auto_discount),
                $order->discounts->where('amount', '>', 0)->pluck('name')->implode(', '),
            ] : []),
            ...($returns ? [$item?->returned_qty, $this->number($order->returned_amount), $order->return_state->label()] : []),
            ...($shipments ? $this->shipmentCells($order) : []),
        ];
    }

    /** @return array{0: float|string|null, 1: int} */
    private function pointsCells(Order $order): array
    {
        return [$this->number($order->points_discount), (int) $order->points_accrued];
    }

    /** @return array{0: float|string|null, 1: float|string|null} */
    private function certificateCells(Order $order): array
    {
        return [$this->number($order->certificate_amount), $this->number(Money::toRubles(OrderTenderLines::due($order)))];
    }

    /** @return array{0: float|string|null, 1: string|null} */
    private function shipmentCells(Order $order): array
    {
        $shipment = $order->shipments->where('state', '!=', ShipmentState::Cancelled)->sortByDesc('id')->first();

        return [$this->number($shipment?->carrier_cost), $shipment?->delivery_state?->label()];
    }

    /** A number cell; in the exchange file a string with two decimals (NF-180). */
    private function number(?string $value): float|string|null
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $this->textMoney ? Money::toRubles(Money::fromRubles($value)) : (float) $value;
    }
}
