<?php

declare(strict_types=1);

namespace App\Services\Demo;

use App\Enums\ConsentSource;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Models\Cart;
use App\Models\CustomerGroup;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Analytics\TrafficSource;
use App\Services\Cart\CartService;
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
use App\Services\Sales\CheckoutMethods;
use App\Services\Users\PermissionService;
use App\Settings\OrderDeskSettings;
use App\Support\Money;
use Carbon\Carbon;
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
 * in memory only for the write and are never saved, so they stay off afterwards. Idempotent by the customer address of
 * every request; manual orders and payments need a staff member and are skipped (not remembered) without one.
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

    public function __construct(private readonly CheckoutMethods $methods) {}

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

            $actor = $this->actor();

            if ($actor === null) {
                $warnings[] = __('demo.orders_need_staff');
            }

            $this->storefront($actor, $warnings);
            $this->reservationAndInquiry($actor, $warnings);

            if ($actor !== null) {
                $this->manual($actor, $warnings);
            }
        } finally {
            Event::swap($events);
            Carbon::setTestNow($testNow);

            foreach ($before as $key => $value) {
                $desk->{$key} = $value;
            }

            app(NewRequestsCounter::class)->forget();
        }

        return $warnings;
    }

    /** Removes the demo requests (`shop:demo --fresh`); active ones give their stock back first. */
    public function fresh(): void
    {
        $events = app('events');
        Event::swap(new NullDispatcher($events));

        try {
            Order::withTrashed()->where('customer_email', 'like', 'demo-order-%@example.com')->get()->each(function (Order $order): void {
                if (! $order->trashed()) {
                    app(OrderService::class)->delete($order);
                }

                Order::withTrashed()->find($order->id)?->forceDelete();
            });
        } finally {
            Event::swap($events);
        }
    }

    /** Purchase prices (60 % of the price) for demo goods that have none; one card is left without for «Без закупочной цены». */
    private function seedCostPrices(): void
    {
        $products = Product::withTrashed()->where('sku', 'like', DemoCatalogSeeder::SKU_PREFIX.'%')
            ->where('sku', '!=', DemoFeatureSeeder::NO_PHOTO_SKU);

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

    private function actor(): ?User
    {
        $permissions = app(PermissionService::class);

        return User::query()->where('is_active', true)->orderBy('id')->get()
            ->first(fn (User $user): bool => $permissions->allows($user, 'orders.create') && $permissions->allows($user, 'orders.payment'));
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
    private function storefront(?User $actor, array &$warnings): void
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

                $this->finish($order, $status, $paid, $actor);
            } catch (Throwable $e) {
                $warnings[] = 'demo order '.$number.': '.$e->getMessage();
            } finally {
                $cart?->delete();
                Carbon::setTestNow(null);
            }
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
    private function reservationAndInquiry(?User $actor, array &$warnings): void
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
                $orders->changeStatus($reservation, OrderStatus::Reserved, $actor, quiet: true);
                $orders->changeStatus($reservation, OrderStatus::Completed, $actor, quiet: true);
            }

            if (! $this->exists(self::INQUIRY)) {
                Carbon::setTestNow(null);
                $this->at(1, self::INQUIRY);
                $orders->createInquiry($this->product(20), new InquiryData(
                    1, 'Демо-покупатель '.self::INQUIRY, sprintf('+7900000%04d', self::INQUIRY),
                    sprintf(self::EMAIL, self::INQUIRY), 'Подскажите, когда можно посмотреть?', true, '0.0.0.0',
                ));
            }
        } catch (Throwable $e) {
            $warnings[] = 'demo reservation or inquiry: '.$e->getMessage();
        } finally {
            Carbon::setTestNow(null);
        }
    }

    /**
     * @param  list<string>  $warnings
     */
    private function manual(User $actor, array &$warnings): void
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
