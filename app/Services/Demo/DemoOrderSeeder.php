<?php

declare(strict_types=1);

namespace App\Services\Demo;

use App\Enums\ConsentSource;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\ProductKind;
use App\Models\Cart;
use App\Models\CustomerGroup;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Analytics\TrafficSource;
use App\Services\Cart\CartService;
use App\Services\Delivery\Shipments\ShipmentService;
use App\Services\Orders\CheckoutData;
use App\Services\Orders\EditItem;
use App\Services\Orders\InquiryData;
use App\Services\Orders\ManualOrderData;
use App\Services\Orders\NewRequestsCounter;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderService;
use App\Services\Orders\PaymentData;
use App\Services\Orders\PaymentLedger;
use App\Services\Orders\ReservationData;
use App\Services\Orders\TrackingData;
use App\Services\Reports\ReportDirtyDays;
use App\Services\Sales\CheckoutMethods;
use App\Services\Users\PermissionService;
use App\Settings\CatalogSettings;
use App\Settings\OrderDeskSettings;
use App\Settings\SalesSettings;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Events\NullDispatcher;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Throwable;

/**
 * Demo requests of version 3.1 (NF-88): orders over the last 90 days with different channels and sources, two manual
 * orders, payments of every status and a shipped order with a tracking number, plus purchase prices for the margin.
 *
 * Everything goes through the ordinary services (stock, prices, promo codes, numbers). Nothing is sent: the application
 * events that start mail and Telegram messages are muted while the data is written. The feature switches are turned on
 * in memory only for the write and are never saved, so they stay off afterwards. Because the report listener is muted
 * with them, the days of the demo requests are marked for recalculation here.
 *
 * The first two staff members who may create orders and mark payments act on the requests in turn, so there are two
 * responsible managers; no account is ever created. Idempotent by the customer address of every request. Without a
 * staff member the manual orders are left out (a later run adds them) and the storefront orders are written without
 * payments; a later run does not complete those, `shop:demo --fresh` recreates them.
 *
 * The phones are made up («+7900000NNNN»): the validation has no reserved range for fiction and nothing is sent.
 */
final class DemoOrderSeeder
{
    private const EMAIL = 'demo-order-%d@example.com';

    /**
     * Storefront orders: [number, days ago, [product index, qty], channel, utm source or null, promo code used,
     * final status, payment: paid|partial|refunded|unpaid].
     *
     * @var list<array{0: int, 1: int, 2: list<array{0: int, 1: int}>, 3: OrderChannel, 4: string|null, 5: bool, 6: OrderStatus, 7: string}>
     */
    private const ORDERS = [
        [1, 88, [[5, 1]], OrderChannel::Web, 'yandex', false, OrderStatus::Completed, 'paid'],
        [2, 74, [[10, 2], [13, 1]], OrderChannel::Web, null, true, OrderStatus::Completed, 'paid'],
        [3, 61, [[16, 1]], OrderChannel::Pwa, 'vk', false, OrderStatus::Completed, 'paid'],
        [4, 47, [[37, 1], [10, 1]], OrderChannel::Telegram, null, false, OrderStatus::Cancelled, 'refunded'],
        [5, 35, [[13, 2]], OrderChannel::Web, 'yandex', false, OrderStatus::Completed, 'paid'],
        [6, 24, [[37, 3]], OrderChannel::Web, 'newsletter', true, OrderStatus::Completed, 'paid'],
        [7, 16, [[5, 1], [16, 1]], OrderChannel::Pwa, null, false, OrderStatus::Shipped, 'paid'],
        [8, 9, [[10, 1]], OrderChannel::Telegram, null, false, OrderStatus::Confirmed, 'partial'],
        [9, 5, [[37, 1]], OrderChannel::Web, 'yandex', false, OrderStatus::Shipped, 'unpaid'],
        [10, 2, [[38, 2]], OrderChannel::Web, 'vk', false, OrderStatus::Confirmed, 'unpaid'],
        [11, 0, [[13, 1]], OrderChannel::Web, null, false, OrderStatus::New, 'unpaid'],
    ];

    /** Numbers of the manual orders, the reservation and the inquiry. */
    private const MANUAL = [21 => [42, 'opt', [[10, 12]]], 22 => [12, null, [[16, 1], [13, 1]]]];

    private const RESERVATION = 31;

    private const INQUIRY = 32;

    private const EXPIRED_RESERVATION = 33;

    /** NF-146: the completed order with a bundle. */
    private const BUNDLE = 41;

    /** @var list<User> up to two staff members who act on the demo requests */
    private array $actors = [];

    public function __construct(
        private readonly CheckoutMethods $methods,
        private readonly ReportDirtyDays $reportDays,
    ) {}

    /**
     * @return list<string> warnings
     */
    public function run(): array
    {
        $this->seedCostPrices();

        $desk = app(OrderDeskSettings::class);
        $keys = ['payments_enabled', 'tracking_enabled', 'manual_order_enabled', 'manual_notify_shop', 'manual_order_status'];
        $before = array_map(fn (string $key): mixed => $desk->{$key}, array_combine($keys, $keys));
        $testNow = Carbon::getTestNow();
        $events = app('events');
        $warnings = [];

        try {
            $desk->payments_enabled = true;
            $desk->tracking_enabled = true;
            $desk->manual_order_enabled = true;
            $desk->manual_notify_shop = false;
            $desk->manual_order_status = OrderStatus::New;
            // NF-88: nothing is sent for made-up customers.
            Event::swap(new NullDispatcher($events));

            $this->actors = $this->staff();

            if ($this->actors === []) {
                $warnings[] = __('demo.orders_need_staff');
            }

            $this->storefront($warnings);
            $this->bundleOrder($warnings);
            $this->reservationAndInquiry($warnings);

            if ($this->actors !== []) {
                $this->manual($warnings);
            }
        } finally {
            Event::swap($events);
            Carbon::setTestNow($testNow);

            foreach ($before as $key => $value) {
                $desk->{$key} = $value;
            }

            app(NewRequestsCounter::class)->forget();
            $this->markReportDays($this->demoOrders()->get(['id', 'created_at']));
        }

        return $warnings;
    }

    /** Removes the demo requests (`shop:demo --fresh`); active ones give their stock back first. */
    public function fresh(): void
    {
        $events = app('events');
        Event::swap(new NullDispatcher($events));
        $orders = $this->demoOrders()->get();

        // SH-02: a shipment forbids deleting its order; its events go with it.
        app(ShipmentService::class)->purgeForOrders(array_values(array_map(intval(...), $orders->modelKeys())));

        // RT-21: a posted demo return would refuse the deletion.
        app(DemoWarehouseSeeder::class)->removeReturns($orders->modelKeys());

        try {
            foreach ($orders as $order) {
                if (! $order->trashed()) {
                    app(OrderService::class)->delete($order);
                }

                Order::withTrashed()->find($order->id)?->forceDelete();
            }
        } finally {
            Event::swap($events);
            $this->markReportDays($orders);
        }
    }

    /**
     * @return Builder<Order>
     */
    private function demoOrders(): Builder
    {
        return Order::withTrashed()->where('customer_email', 'like', 'demo-order-%@example.com');
    }

    /**
     * RP-07: the sales reports learn of the demo requests, and of their removal, while the reports are on.
     *
     * @param  Collection<int, Order>  $orders
     */
    private function markReportDays(Collection $orders): void
    {
        if (! $this->reportDays->enabled()) {
            return;
        }

        foreach ($orders as $order) {
            $this->reportDays->markOrder($order);
        }
    }

    /** Purchase prices (60 % of the price) for demo goods that have none; one card is left without for «Без закупочной цены». */
    private function seedCostPrices(): void
    {
        // A bundle has no purchase price of its own (BN-22).
        $products = Product::withTrashed()->where('sku', 'like', DemoCatalogSeeder::SKU_PREFIX.'%')
            ->where('sku', '!=', DemoFeatureSeeder::NO_PHOTO_SKU)->where('kind', ProductKind::Simple->value);

        foreach ((clone $products)->whereNull('cost_price')->get(['id', 'base_price']) as $product) {
            Product::withTrashed()->whereKey($product->id)->toBase()->update(['cost_price' => $this->cost($product->base_price)]);
        }

        ProductVariant::query()->whereIn('product_id', (clone $products)->select('id'))->whereNull('cost_price')
            ->with('product:id,base_price')->get()
            ->each(fn (ProductVariant $variant) => ProductVariant::query()->whereKey($variant->id)->toBase()
                ->update(['cost_price' => $this->cost($variant->price ?? $variant->product->base_price)]));
    }

    private function cost(?string $price): string
    {
        return Money::toRubles(intdiv(Money::fromRubles((string) ($price ?? '0')) * 60, 100));
    }

    /**
     * @return list<User>
     */
    private function staff(): array
    {
        $permissions = app(PermissionService::class);

        return array_values(User::query()->where('is_active', true)->orderBy('id')->get()
            ->filter(fn (User $user): bool => $permissions->allows($user, 'orders.create') && $permissions->allows($user, 'orders.payment'))
            ->take(2)
            ->all());
    }

    /** The staff member of the request with this number: the two take turns. */
    private function actor(int $number): ?User
    {
        return $this->actors === [] ? null : $this->actors[$number % count($this->actors)];
    }

    private function exists(int $number): bool
    {
        return Order::withTrashed()->where('customer_email', sprintf(self::EMAIL, $number))->exists();
    }

    private function at(int $daysAgo, int $number): void
    {
        // Never later than now: a payment or a status cannot be in the future.
        Carbon::setTestNow(null);
        $moment = now()->subDays($daysAgo)->setTime(10 + $number % 8, ($number * 7) % 60);
        Carbon::setTestNow($moment->greaterThan(now()) ? now() : $moment);
    }

    private function product(int $index): Product
    {
        return Product::query()->where('sku', DemoCatalogSeeder::sku($index))->firstOrFail();
    }

    /**
     * @param  list<string>  $warnings
     */
    private function storefront(array &$warnings): void
    {
        $delivery = $this->methods->allDeliveries()[0]->key ?? '';
        $payment = $this->methods->allPayments()[0]->key ?? '';

        foreach (self::ORDERS as [$number, $days, $lines, $channel, $utm, $promo, $status, $paid]) {
            if ($this->exists($number)) {
                continue;
            }

            $cart = null;

            try {
                Carbon::setTestNow(null);
                $this->at($days, $number);
                $cart = Cart::query()->create(['token' => (string) Str::uuid()]);

                foreach ($lines as [$index, $qty]) {
                    app(CartService::class)->add($cart, $this->product($index), $qty);
                }

                if ($promo) {
                    $cart->forceFill(['promo_code' => DemoWholesaleSeeder::PROMO_CODE, 'promo_applied_manually' => true])->save();
                }

                $order = app(OrderService::class)->createFromCart($cart, new CheckoutData(
                    name: 'Демо-покупатель '.$number,
                    phone: sprintf('+7900000%04d', $number),
                    email: sprintf(self::EMAIL, $number),
                    deliveryKey: $delivery,
                    address: 'г. Демонстрационск, ул. Примерная, 1',
                    paymentKey: $payment,
                    comment: null,
                    consent: true,
                    ip: '0.0.0.0',
                    channel: $channel,
                    source: $utm === null ? null : TrafficSource::from(['utm_source' => $utm, 'utm_medium' => 'cpc', 'utm_campaign' => 'demo']),
                ));

                $this->finish($order, $status, $paid, $this->actor($number));
            } catch (Throwable $e) {
                $warnings[] = 'demo order '.$number.': '.$e->getMessage();
            } finally {
                $cart?->delete();
                Carbon::setTestNow(null);
            }
        }
    }

    /**
     * NF-146: one completed order with the demo set, written by the ordinary checkout (snapshot and stock). Bundles are
     * on in memory only.
     *
     * @param  list<string>  $warnings
     */
    private function bundleOrder(array &$warnings): void
    {
        $bundle = Product::query()->where('sku', DemoBundleSeeder::SET_SKU)->where('kind', ProductKind::Bundle->value)->first();
        $catalog = app(CatalogSettings::class);

        if ($bundle === null || $catalog->bundles_used_at === null || $this->exists(self::BUNDLE)) {
            return;
        }

        $enabled = $catalog->bundles_enabled;
        $cart = null;

        try {
            $catalog->bundles_enabled = true;
            Carbon::setTestNow(null);
            $this->at(12, self::BUNDLE);
            $cart = Cart::query()->create(['token' => (string) Str::uuid()]);
            app(CartService::class)->add($cart, $bundle);
            $order = app(OrderService::class)->createFromCart($cart, new CheckoutData(
                name: 'Демо-покупатель '.self::BUNDLE,
                phone: sprintf('+7900000%04d', self::BUNDLE),
                email: sprintf(self::EMAIL, self::BUNDLE),
                deliveryKey: $this->methods->allDeliveries()[0]->key ?? '',
                address: 'г. Демонстрационск, ул. Примерная, 1',
                paymentKey: $this->methods->allPayments()[0]->key ?? '',
                comment: null,
                consent: true,
                ip: '0.0.0.0',
                channel: OrderChannel::Web,
            ));
            $this->finish($order, OrderStatus::Completed, 'paid', $this->actor(self::BUNDLE));
        } catch (Throwable $e) {
            $warnings[] = 'demo bundle order: '.$e->getMessage();
        } finally {
            $catalog->bundles_enabled = $enabled;
            $cart?->delete();
            Carbon::setTestNow(null);
        }
    }

    /** The status path, the payments and the tracking number of one request. */
    private function finish(Order $order, OrderStatus $status, string $paid, ?User $actor): void
    {
        $orders = app(OrderService::class);
        $path = match ($status) {
            OrderStatus::Confirmed => [OrderStatus::Confirmed],
            OrderStatus::Shipped => [OrderStatus::Confirmed, OrderStatus::Shipped],
            OrderStatus::Completed => [OrderStatus::Confirmed, OrderStatus::Shipped, OrderStatus::Completed],
            default => [],
        };

        if ($actor !== null && $paid !== 'unpaid') {
            $ledger = app(PaymentLedger::class);
            $total = Money::fromRubles((string) $order->total);
            $amount = $paid === 'partial' ? intdiv($total, 2) : $total;
            $ledger->recordPayment($order->id, (int) $order->refresh()->version, new PaymentData($amount, method: $order->payment_method), $actor);

            if ($paid === 'refunded') {
                $orders->changeStatus($order, OrderStatus::Cancelled, $actor, quiet: true);
                $ledger->refund($order->id, (int) $order->refresh()->version, new PaymentData($amount, comment: 'Демонстрационный возврат'), $actor);

                return;
            }
        } elseif ($status === OrderStatus::Cancelled) {
            $path = [OrderStatus::Cancelled];
        }

        foreach ($path as $step) {
            $tracking = $step === OrderStatus::Shipped && $order->refresh()->delivery_method !== null
                ? new TrackingData('cdek', 'DEMO'.str_pad((string) $order->id, 8, '0', STR_PAD_LEFT))
                : null;
            $orders->changeStatus($order, $step, $actor, quiet: true, tracking: $tracking);
        }
    }

    /**
     * @param  list<string>  $warnings
     */
    private function reservationAndInquiry(array &$warnings): void
    {
        $orders = app(OrderService::class);

        try {
            if (! $this->exists(self::RESERVATION)) {
                $this->at(20, self::RESERVATION);
                $reservation = $orders->createReservation($this->product(25), new ReservationData(
                    1, 'Демо-покупатель '.self::RESERVATION, sprintf('+7900000%04d', self::RESERVATION),
                    sprintf(self::EMAIL, self::RESERVATION), null, null, true, '0.0.0.0',
                ));

                // Closed at once: an open hold would expire later and send its messages.
                $actor = $this->actor(self::RESERVATION);
                $orders->changeStatus($reservation, OrderStatus::Reserved, $actor, quiet: true);
                $orders->changeStatus($reservation, OrderStatus::Completed, $actor, quiet: true);
            }
        } catch (Throwable $e) {
            $warnings[] = 'demo reservation: '.$e->getMessage();
        } finally {
            Carbon::setTestNow(null);
        }

        try {
            $this->expiredReservation($warnings);
        } catch (Throwable $e) {
            $warnings[] = 'demo expired reservation: '.$e->getMessage();
        } finally {
            Carbon::setTestNow(null);
        }

        try {
            if (! $this->exists(self::INQUIRY)) {
                $this->at(1, self::INQUIRY);
                $orders->createInquiry($this->product(20), new InquiryData(
                    1, 'Демо-покупатель '.self::INQUIRY, sprintf('+7900000%04d', self::INQUIRY),
                    sprintf(self::EMAIL, self::INQUIRY), 'Подскажите, когда можно посмотреть?', true, '0.0.0.0',
                ));
            }
        } catch (Throwable $e) {
            $warnings[] = 'demo inquiry: '.$e->getMessage();
        } finally {
            Carbon::setTestNow(null);
        }
    }

    /**
     * A reservation that ran out, written at a past moment through the same expiry as the schedule. That expiry takes
     * every overdue hold, so it runs only when no hold of the shop itself was overdue then; otherwise it is left out with
     * a warning.
     *
     * @param  list<string>  $warnings
     */
    private function expiredReservation(array &$warnings): void
    {
        if ($this->exists(self::EXPIRED_RESERVATION)) {
            return;
        }

        $hours = app(SalesSettings::class)->reservation_hours;
        $this->at(intdiv($hours, 24) + 10, self::EXPIRED_RESERVATION);

        $overdue = Order::query()->where('type', OrderType::Reservation->value)
            ->whereIn('status', [OrderStatus::New->value, OrderStatus::Reserved->value])
            ->where('reserved_until', '<', now()->addHours($hours + 1))
            ->exists();

        if ($overdue) {
            $warnings[] = (string) __('demo.expired_reservation_skipped');

            return;
        }

        $reservation = app(OrderService::class)->createReservation($this->product(26), new ReservationData(
            1, 'Демо-покупатель '.self::EXPIRED_RESERVATION, sprintf('+7900000%04d', self::EXPIRED_RESERVATION),
            sprintf(self::EMAIL, self::EXPIRED_RESERVATION), null, null, true, '0.0.0.0',
        ));

        Carbon::setTestNow($reservation->reserved_until?->copy()->addMinute());
        app(OrderService::class)->expireReservations();
    }

    /**
     * @param  list<string>  $warnings
     */
    private function manual(array &$warnings): void
    {
        $desk = app(OrderDeskSettings::class);
        $delivery = $this->methods->allDeliveries()[0]->key ?? null;
        $payment = $this->methods->allPayments()[0]->key ?? null;

        foreach (self::MANUAL as $number => [$days, $groupCode, $lines]) {
            if ($this->exists($number)) {
                continue;
            }

            try {
                Carbon::setTestNow(null);
                $this->at($days, $number);
                // Choosing a price group needs the right to set prices.
                $pricer = $groupCode === null ? null : collect($this->actors)->first(fn (User $user): bool => app(PermissionService::class)->allows($user, 'orders.edit_prices'));
                $actor = $pricer ?? $this->actors[$number % count($this->actors)];
                $groupCode = $pricer === null ? null : $groupCode;
                $group = $groupCode === null ? null : CustomerGroup::query()->where('code', $groupCode)->where('is_active', true)->value('id');

                $order = app(OrderEditor::class)->createManual(new ManualOrderData(
                    uuid: (string) Str::uuid(),
                    items: array_map(fn (array $line): EditItem => new EditItem(null, $this->product($line[0])->id, null, $line[1], null), $lines),
                    customerName: 'Демо-покупатель '.$number,
                    customerPhone: sprintf('+7900000%04d', $number),
                    customerEmail: sprintf(self::EMAIL, $number),
                    groupId: $group === null ? null : (int) $group,
                    deliveryMethod: $delivery,
                    deliveryAddress: 'г. Демонстрационск, ул. Примерная, 2',
                    paymentMethod: $payment,
                    source: $desk->manual_order_sources[$number % 2] ?? $desk->manual_order_sources[0] ?? null,
                    consent: true,
                    consentSource: ConsentSource::Verbal,
                ), $actor);

                $this->finish($order, $number === 21 ? OrderStatus::Completed : OrderStatus::Confirmed, $number === 21 ? 'paid' : 'unpaid', $actor);
            } catch (Throwable $e) {
                $warnings[] = 'demo manual order '.$number.': '.$e->getMessage();
            } finally {
                Carbon::setTestNow(null);
            }
        }
    }
}
