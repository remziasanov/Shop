<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Enums\OrderChannel;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemComponent;
use App\Models\Tag;
use App\Settings\IntegrationSettings;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The one representation of a request for the outside (D-398, WH-04, API-06): webhooks, the API and the exchange build
 * their data here, so a field cannot exist in one of them and be forgotten in another.
 *
 * Customer contacts (name, phone, e-mail, delivery address, comment, payer requisites and company name) are a separate
 * `customer` block that appears only when the caller has the separate permission (`with_contacts` of a webhook address,
 * the `orders.contacts` ability of a token) AND the policy flag `integrations_policy_ack` is set (NF-178). Never
 * included, with or without contacts: the staff comment, the buyer's IP and browser, consent marks, purchase prices,
 * gift certificate and promo codes (only the discount amounts), points balances and the tracking number.
 *
 * Money is a string with two decimals ("1234.50"), quantities are integers, dates ISO 8601 with the offset. New fields
 * may be added without a new version of the format; removing or changing one needs a new version.
 *
 * To build many requests without a query per request, use {@see buildMany()}.
 */
final class OrderPayload
{
    public function __construct(private readonly IntegrationSettings $settings) {}

    /**
     * The relations {@see build()} reads.
     *
     * @return list<string>
     */
    public function relations(bool $withContacts = false): array
    {
        if (! $this->settings->tags_enabled) {
            return ['items.components'];
        }

        // AR-02: the tags of the customer belong to the `customer` block only.
        return ['items.components', 'tags', ...($withContacts && $this->settings->integrations_policy_ack ? ['customer.tags'] : [])];
    }

    /**
     * A page of requests in the same number of queries whatever its size: the tags of the requests and of their customers
     * come with one query, so a page with contacts costs no more than one without (NF-176).
     *
     * @param  Collection<int, Order>  $orders
     * @return list<array<string, mixed>>
     */
    public function buildMany(Collection $orders, bool $withContacts = false): array
    {
        if (! $this->withCustomerTags($withContacts)) {
            $orders->loadMissing($this->relations($withContacts));

            return array_values($orders->map(fn (Order $order): array => $this->build($order, $withContacts))->all());
        }

        $orders->loadMissing('items.components');
        [$own, $customers] = $this->tagNames($orders);

        return array_values($orders->map(fn (Order $order): array => $order->trashed()
            ? $this->tombstone($order)
            : $this->compose($order, $withContacts, null, $own[$order->id] ?? [], $customers[(int) $order->customer_id] ?? []))->all());
    }

    /**
     * @param  bool  $withContacts  the separate permission of the receiver
     * @param  int|null  $maxItems  send at most this many lines and mark `items_truncated` (WH-04)
     * @return array<string, mixed>
     */
    public function build(Order $order, bool $withContacts = false, ?int $maxItems = null): array
    {
        if ($order->trashed()) {
            return $this->tombstone($order);
        }

        $order->loadMissing($this->relations($withContacts));

        return $this->compose(
            $order,
            $withContacts,
            $maxItems,
            $this->settings->tags_enabled ? array_values($order->tags->map(fn (Tag $tag): string => $tag->name)->all()) : [],
            $this->withCustomerTags($withContacts) && $order->customer !== null
                ? array_values($order->customer->tags->map(fn (Tag $tag): string => $tag->name)->all())
                : [],
        );
    }

    /**
     * API-06: a deleted request is a tombstone, so the receiver learns about the deletion.
     *
     * @return array<string, mixed>
     */
    private function tombstone(Order $order): array
    {
        return ['number' => $order->number, 'uuid' => $order->uuid, 'deleted' => true, 'deleted_at' => $this->date($order->deleted_at)];
    }

    private function withCustomerTags(bool $withContacts): bool
    {
        return $withContacts && $this->settings->tags_enabled && $this->settings->integrations_policy_ack;
    }

    /**
     * The tag names of the requests (by request id) and of their customers (by customer id), in one query.
     *
     * @param  Collection<int, Order>  $orders
     * @return array{0: array<int, list<string>>, 1: array<int, list<string>>}
     */
    private function tagNames(Collection $orders): array
    {
        $query = fn (string $pivot, string $column, array $ids, int $customer) => DB::table($pivot)
            ->join('tags', 'tags.id', '=', $pivot.'.tag_id')
            ->whereIn($pivot.'.'.$column, $ids)
            ->select([$pivot.'.'.$column.' as owner', 'tags.id', 'tags.name', 'tags.position'])
            ->selectRaw($customer.' as of_customer');

        $rows = $query('order_tag', 'order_id', $orders->modelKeys(), 0)
            ->unionAll($query('customer_tag', 'customer_id', $orders->pluck('customer_id')->filter()->unique()->values()->all(), 1))
            ->get()
            ->sortBy([['position', 'asc'], ['id', 'asc']]);
        $names = [[], []];

        foreach ($rows as $row) {
            $names[(int) $row->of_customer][(int) $row->owner][] = (string) $row->name;
        }

        return [$names[0], $names[1]];
    }

    /**
     * @param  list<string>  $tags
     * @param  list<string>  $customerTags
     * @return array<string, mixed>
     */
    private function compose(Order $order, bool $withContacts, ?int $maxItems, array $tags, array $customerTags): array
    {
        $items = $order->items;
        $truncated = $maxItems !== null && $items->count() > $maxItems;

        if ($truncated) {
            $items = $items->take($maxItems);
        }

        $payload = [
            'number' => $order->number,
            'uuid' => $order->uuid,
            'type' => $order->type->value,
            'status' => $order->status->value,
            'payment_status' => $order->payment_status->value,
            // The column default: a model that was not reloaded after the insert has no value yet.
            'version' => (int) ($order->version ?? 1),
            'channel' => $this->channel($order),
            'created_at' => $this->date($order->created_at),
            'updated_at' => $this->date($order->updated_at),
            'completed_at' => $this->date($order->completed_at),
            'paid_at' => $this->date($order->paid_at),
            'reserved_until' => $this->date($order->reserved_until),
            'desired_date' => $order->desired_date?->format('Y-m-d'),
            'delivery_method' => $order->delivery_method,
            'payment_method' => $order->payment_method,
            'totals' => [
                'items' => $order->items_total,
                'delivery' => $order->delivery_price,
                'promo_discount' => $order->promo_discount ?? '0.00',
                'auto_discount' => $order->auto_discount,
                'manual_discount' => $order->manual_discount ?? '0.00',
                'points_discount' => $order->points_discount ?? '0.00',
                'certificate' => $order->certificate_amount ?? '0.00',
                'total' => $order->total,
                'paid' => $order->paid_amount,
                'returned' => $order->returned_amount,
            ],
            'items' => array_values($items->map(fn (OrderItem $item): array => $this->item($item))->all()),
            'customer_id' => $order->customer_id,
            'has_company' => $order->customer_company_id !== null || $this->company($order) !== null,
        ];

        if ($truncated) {
            $payload['items_truncated'] = true;
        }

        if ($this->settings->tags_enabled) {
            $payload['tags'] = $tags;
        }

        if ($withContacts && $this->settings->integrations_policy_ack) {
            $payload['customer'] = [
                'name' => $order->customer_name,
                'phone' => $order->customer_phone,
                'email' => $order->customer_email,
                'delivery_address' => $order->delivery_address,
                'comment' => $order->customer_comment,
                'company' => $this->company($order),
            ];

            if ($this->settings->tags_enabled) {
                $payload['customer']['tags'] = $customerTags;
            }
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function item(OrderItem $item): array
    {
        $line = [
            'sku' => $item->sku,
            'name' => $item->name,
            'variant' => $item->variant_label,
            'unit' => $item->unit,
            'quantity' => $item->qty,
            'returned_quantity' => $item->returned_qty,
            'price' => $item->price,
            'promo_discount' => $item->promo_discount ?? '0.00',
            'auto_discount' => $item->auto_discount,
            'points_discount' => $item->points_discount ?? '0.00',
            'total' => $item->total,
        ];

        if ($item->is_bundle) {
            $line['components'] = array_values($item->components->map(fn (OrderItemComponent $part): array => [
                'sku' => $part->sku,
                'name' => $part->name,
                'variant' => $part->variant_label,
                'unit' => $part->unit,
                'quantity' => $part->qty,
                'amount' => $part->amount,
            ])->all());
        }

        return $line;
    }

    /**
     * The payer requisites of the moment of the order (CX-10).
     *
     * @return array<string, mixed>|null
     */
    private function company(Order $order): ?array
    {
        $company = is_array($order->payer_snapshot) ? ($order->payer_snapshot['company'] ?? null) : null;

        if (! is_array($company)) {
            return null;
        }

        return array_intersect_key($company, array_flip(['name', 'inn', 'kpp', 'ogrn', 'legal_address']));
    }

    /**
     * Null only for a model that was not reloaded after the insert (the column has a default).
     */
    private function channel(Order $order): ?string
    {
        $channel = $order->getAttributeValue('channel');

        return $channel instanceof OrderChannel ? $channel->value : null;
    }

    private function date(?DateTimeInterface $date): ?string
    {
        return $date?->format(DateTimeInterface::ATOM);
    }
}
