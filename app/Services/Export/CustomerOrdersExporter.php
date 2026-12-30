<?php

declare(strict_types=1);

namespace App\Services\Export;

use App\Enums\OrderType;
use App\Models\CompanyMember;
use App\Models\CookieConsent;
use App\Models\CookieConsentText;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemComponent;
use App\Services\Bundles\BundleFeatures;
use App\Services\Customers\Companies\CompanyAccess;
use App\Services\Loyalty\LoyaltyFeatures;
use App\Settings\B2bSettings;
use App\Settings\LegalSettings;
use App\Settings\OrderDeskSettings;
use App\Settings\WarehouseSettings;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Throwable;

/**
 * Data of the order history export of a customer (CX-01, CX-02, CX-03, TZ 18.6): the query of the customer's own
 * requests (always `customer_id = :customer`, the `(customer_id, created_at)` index), the Excel file and the chunked
 * order stream for the PDF. The set is described by a serializable parameter array, so the same export can run in the
 * web request or in the queue.
 *
 * Excel: sheet «Заказы» (one row per order) and, with items, sheet «Состав» (one row per item, chunks of 500).
 * Text cells that start with `=`, `+`, `-`, `@` get an apostrophe prefix against formula injection (TZ 18.8).
 *
 * @phpstan-type Params array{from: string, until: string, types: list<string>, statuses: list<string>, with_items: bool}
 */
final class CustomerOrdersExporter
{
    /** Orders per chunk of the PDF data (memory). */
    public const PDF_CHUNK = 100;

    /** Item rows per chunk of the «Состав» sheet. */
    public const ITEM_CHUNK = 500;

    /** Order rows per chunk of the «Заказы» sheet. */
    public const ORDER_CHUNK = 500;

    /** Rows per chunk of the consent journal sheet. */
    public const CONSENT_CHUNK = 500;

    public function __construct(private readonly int $consentChunk = self::CONSENT_CHUNK) {}

    /**
     * @param  Params  $params
     * @return Builder<Order>
     */
    public function query(Customer $customer, array $params): Builder
    {
        $query = Order::query();
        $this->constrain($query, $customer, $params);

        return $query;
    }

    /**
     * Requests the export would contain.
     *
     * @param  Params  $params
     */
    public function countOrders(Customer $customer, array $params): int
    {
        return $this->query($customer, $params)->count();
    }

    /**
     * Items of those requests.
     *
     * @param  Params  $params
     */
    public function countItems(Customer $customer, array $params): int
    {
        return $this->itemsQuery($customer, $params)->count();
    }

    /**
     * Rows of the Excel file: requests plus, with items, their positions (CX-05).
     *
     * @param  Params  $params
     */
    public function excelRows(Customer $customer, array $params): int
    {
        return $this->countOrders($customer, $params) + ($params['with_items'] ? $this->countItems($customer, $params) : 0);
    }

    /**
     * Orders in chunks of {@see PDF_CHUNK}, oldest first, with their items when asked; no more than one chunk is held.
     *
     * @param  Params  $params
     * @return Generator<int, list<Order>>
     */
    public function chunks(Customer $customer, array $params, bool $withItems): Generator
    {
        $query = $this->query($customer, $params)->orderBy('orders.created_at')->orderBy('orders.id');

        if ($withItems) {
            $query->with('items');
        }

        for ($page = 1; ; $page++) {
            $orders = (clone $query)->forPage($page, self::PDF_CHUNK)->get();

            if ($orders->isEmpty()) {
                return;
            }

            yield array_values($orders->all());

            if ($orders->count() < self::PDF_CHUNK) {
                return;
            }
        }
    }

    /**
     * Writes the .xlsx file and returns the number of rows (orders plus items).
     *
     * @param  Params  $params
     */
    public function writeXlsx(Customer $customer, array $params, string $path): int
    {
        $book = new XlsxBook($path);
        $rows = 0;

        // PS-10, TR-07: the columns of a feature only while the customer may see it.
        $payments = self::showsPayment();
        $tracking = app(OrderDeskSettings::class)->tracking_enabled;
        // RT-20: the column only while the buyer sees returns.
        $returns = self::showsReturns();
        // LP-33.
        $points = app(LoyaltyFeatures::class)->enabled();

        try {
            $book->sheet(__('customer_export.xlsx.orders_sheet'), [1 => 14, 2 => 14, 3 => 18, 4 => 20, 5 => 28, 6 => 14, 7 => 14, 8 => 16, 9 => 20, 10 => 22]);
            $book->header(array_map(
                fn (string $key): string => __('customer_export.xlsx.orders.'.$key),
                ['number', 'type', 'date', 'status', 'delivery_method', 'delivery_price', 'discount', 'total',
                    ...($payments ? ['payment'] : []), ...($tracking ? ['tracking_number'] : []), ...($returns ? ['returned'] : []), ...($points ? ['points_paid', 'points_accrued'] : [])],
            ));

            $this->query($customer, $params)
                ->chunkById(self::ORDER_CHUNK, function ($orders) use ($book, &$rows, $payments, $tracking, $returns, $points): void {
                    foreach ($orders as $order) {
                        $book->row([...$this->orderRow($order, $payments, $tracking, $returns), ...($points ? [self::number($order->points_discount), (int) $order->points_accrued] : [])]);
                        $rows++;
                    }
                }, 'orders.id', 'id');

            if ($params['with_items']) {
                $book->sheet(__('customer_export.xlsx.items_sheet'), [1 => 14, 2 => 16, 3 => 44, 4 => 26, 5 => 10, 6 => 14, 7 => 14]);
                // BN-37: the composition of bundle lines, only while bundles are on.
                $bundles = app(BundleFeatures::class)->enabled();
                $book->header(array_map(
                    fn (string $key): string => __('customer_export.xlsx.items.'.$key),
                    ['number', 'sku', 'name', 'variant', 'qty', 'price', 'sum', ...($bundles ? ['bundle_parts'] : [])],
                ));

                $this->itemsQuery($customer, $params)
                    ->select('order_items.*', 'orders.number as order_number')
                    ->chunkById(self::ITEM_CHUNK, function ($items) use ($book, &$rows, $bundles): void {
                        $parts = $bundles ? $this->partsOf($items) : [];

                        foreach ($items as $item) {
                            $book->row([...$this->itemRow($item), ...($bundles ? [self::safeText($parts[$item->id] ?? null)] : [])]);
                            $rows++;
                        }
                    }, 'order_items.id', 'id');
            }

            $this->writeConsents($book, $customer);
            $this->writeCompanies($book, $customer);
        } finally {
            $book->close();
        }

        return $rows;
    }

    /**
     * CK-15: the customer has no order at all, only lines of the consent journal; no query while it was never on.
     */
    public function hasConsentsOnly(Customer $customer): bool
    {
        return app(LegalSettings::class)->cookie_journal_seen
            && CookieConsent::query()->where('customer_id', $customer->id)->exists()
            && ! Order::query()->where('customer_id', $customer->id)->exists();
    }

    /**
     * Lines of the cookie consent journal the Excel file carries; no query while the journal was never on.
     */
    public function consentRows(Customer $customer): int
    {
        return app(LegalSettings::class)->cookie_journal_seen
            ? CookieConsent::query()->where('customer_id', $customer->id)->count()
            : 0;
    }

    /**
     * CK-15: the customer's lines of the cookie consent journal; not part of the hard row limit of the history, but
     * counted when choosing between the request and the queue.
     */
    private function writeConsents(XlsxBook $book, Customer $customer): void
    {
        if (! app(LegalSettings::class)->cookie_journal_seen) {
            return;
        }

        $consents = CookieConsent::query()->where('customer_id', $customer->id);

        if (! (clone $consents)->exists()) {
            return;
        }

        $book->sheet(__('cookies.journal.sheet'), [1 => 18, 2 => 22, 3 => 12, 4 => 12, 5 => 18, 6 => 10, 7 => 20, 8 => 40, 9 => 100]);
        $book->header(array_map(fn (string $key): string => __('cookies.journal.'.$key), ['time', 'action', 'analytics', 'marketing', 'source', 'channel', 'ip', 'user_agent', 'text']));

        // All lines, in chunks; the texts of a chunk are read with one query.
        $consents->chunkById($this->consentChunk, function ($rows) use ($book): void {
            $texts = CookieConsentText::query()->whereIn('hash', $rows->pluck('text_hash')->unique()->values()->all())->pluck('body', 'hash');

            foreach ($rows as $consent) {
                $book->row([
                    $consent->created_at?->format('d.m.Y H:i'),
                    $consent->action->label(),
                    __($consent->analytics ? 'cookies.page.on' : 'cookies.page.off'),
                    __($consent->marketing ? 'cookies.page.on' : 'cookies.page.off'),
                    $consent->source->label(),
                    $consent->channel->label(),
                    self::safeText($consent->ip),
                    self::safeText($consent->user_agent),
                    self::safeText($this->agreedText($texts->get($consent->text_hash))),
                ]);
            }
        });
    }

    /**
     * CO-10: the customer's memberships; no query while companies were never on.
     */
    private function writeCompanies(XlsxBook $book, Customer $customer): void
    {
        if (! app(B2bSettings::class)->companies_seen) {
            return;
        }

        $members = CompanyMember::query()->with('company')->where('customer_id', $customer->id)->orderBy('id')->get();

        if ($members->isEmpty()) {
            return;
        }

        $book->sheet(__('b2b.companies.export.sheet'), [1 => 40, 2 => 18, 3 => 22, 4 => 18]);
        $book->header(array_map(fn (string $key): string => __('b2b.companies.export.'.$key), ['company', 'role', 'status', 'joined']));

        foreach ($members as $member) {
            $book->row([
                self::safeText($member->company?->name),
                $member->role->label(),
                __('b2b.companies.statuses.'.$member->status->value),
                $member->joined_at?->format('d.m.Y'),
            ]);
        }
    }

    /**
     * The stored texts of a consent as one cell, a line per text (the writer cuts it to the cell limit).
     */
    private function agreedText(?string $body): string
    {
        $texts = json_decode((string) $body, true);

        if (! is_array($texts)) {
            return __('cookies.journal.text_missing');
        }

        $lines = array_map(
            fn (string $key): string => __('cookies.journal.texts.'.$key).': '.($texts[$key] ?? ''),
            ['banner', 'necessary', 'analytics', 'marketing'],
        );

        return implode("\n", $lines);
    }

    /**
     * A text for a spreadsheet cell: the apostrophe prefix stops a spreadsheet program from treating it as a formula.
     */
    public static function safeText(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }

        return in_array($value[0], ['=', '+', '-', '@', "\t", "\r", "\n"], true) ? "'".$value : $value;
    }

    /**
     * @param  Params  $params
     * @return Builder<OrderItem>
     */
    private function itemsQuery(Customer $customer, array $params): Builder
    {
        $query = OrderItem::query()->join('orders', 'orders.id', '=', 'order_items.order_id')->whereNull('orders.deleted_at');
        $this->constrain($query, $customer, $params);

        return $query;
    }

    /**
     * @param  Builder<*>|QueryBuilder  $query  a query on `orders` or joined with it
     * @param  Params  $params
     */
    private function constrain(Builder|QueryBuilder $query, Customer $customer, array $params): void
    {
        // Own requests only, and not those of a company that is closed to the customer now (CO-04).
        $query->where('orders.customer_id', $customer->id);
        app(CompanyAccess::class)->constrainOrders($query, $customer);

        if (($from = self::date($params['from'])) !== null) {
            $query->where('orders.created_at', '>=', $from->startOfDay());
        }

        if (($until = self::date($params['until'])) !== null) {
            $query->where('orders.created_at', '<=', $until->endOfDay());
        }

        if ($params['types'] !== []) {
            $query->whereIn('orders.type', $params['types']);
        }

        if ($params['statuses'] !== []) {
            $query->whereIn('orders.status', $params['statuses']);
        }
    }

    /**
     * @return list<string|int|float|null>
     */
    private function orderRow(Order $order, bool $payments, bool $tracking, bool $returns): array
    {
        $discount = Money::fromRubles((string) $order->auto_discount) + Money::fromRubles((string) $order->promo_discount) + Money::fromRubles((string) $order->manual_discount)
            + Money::fromRubles($order->points_discount ?? '0');

        return [
            self::safeText($order->number),
            $order->type->label(),
            $order->created_at?->format('d.m.Y H:i'),
            $order->status->label($order->type),
            self::safeText($order->delivery_method),
            self::number($order->delivery_price),
            self::number(Money::toRubles($discount)),
            self::number($order->total),
            ...($payments ? [$order->type === OrderType::Inquiry ? null : $order->payment_status->label()] : []),
            ...($tracking ? [self::safeText($order->tracking_number)] : []),
            ...($returns ? [self::number($order->returned_amount)] : []),
        ];
    }

    /** RT-20: the buyer sees returns while the feature and «Показывать возвраты покупателю» are on. */
    public static function showsReturns(): bool
    {
        $warehouse = app(WarehouseSettings::class);

        return $warehouse->returns_enabled && $warehouse->returns_show_in_cabinet;
    }

    /** PS-08: the customer sees the payment status while marks are on and «Показывать статус оплаты покупателю» is. */
    public static function showsPayment(): bool
    {
        $desk = app(OrderDeskSettings::class);

        return $desk->payments_enabled && $desk->payment_show_to_customer;
    }

    /**
     * @return list<string|int|float|null>
     */
    private function itemRow(OrderItem $item): array
    {
        return [
            self::safeText((string) $item->getAttribute('order_number')),
            self::safeText($item->sku),
            self::safeText($item->name),
            self::safeText($item->variant_label),
            $item->qty,
            self::number($item->price),
            self::number($item->total),
        ];
    }

    /**
     * BN-37: «Турка × 2; Кофе × 4» per bundle line of a chunk, one query and none without a bundle.
     *
     * @param  iterable<OrderItem>  $items
     * @return array<int, string> by order item id
     */
    private function partsOf(iterable $items): array
    {
        $ids = [];

        foreach ($items as $item) {
            if ($item->is_bundle) {
                $ids[] = $item->id;
            }
        }

        if ($ids === []) {
            return [];
        }

        $lines = [];

        foreach (OrderItemComponent::query()->whereIn('order_item_id', $ids)->orderBy('position')->orderBy('id')->get() as $part) {
            $lines[$part->order_item_id][] = __('bundles.part_line', ['name' => $part->displayName(), 'qty' => $part->qty]);
        }

        return array_map(fn (array $parts): string => implode('; ', $parts), $lines);
    }

    /**
     * An exact decimal string as the number of an Excel cell (the file format has no decimal type).
     */
    private static function number(?string $value): ?float
    {
        return $value === null || $value === '' ? null : (float) $value;
    }

    private static function date(string $value): ?CarbonImmutable
    {
        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
