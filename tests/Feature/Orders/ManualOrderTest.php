<?php

declare(strict_types=1);

use App\Enums\AgeRestriction;
use App\Enums\AuditAction;
use App\Enums\ConsentSource;
use App\Enums\CustomerNotificationType;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PriceSource;
use App\Enums\SalesMode;
use App\Events\OrderChangedForReports;
use App\Events\OrderCreated;
use App\Events\OrderStatusChanged;
use App\Exceptions\SalesException;
use App\Jobs\SendMailNotification;
use App\Jobs\SendOrderNotifications;
use App\Models\AdminAuditEntry;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\CustomerGroup;
use App\Models\CustomerNotification;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\PromoCode;
use App\Models\PromoRedemption;
use App\Models\TelegramAccount;
use App\Models\TelegramMessage;
use App\Models\User;
use App\Services\Notifications\TelegramNotifier;
use App\Services\Orders\OrderChannelResolver;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderQuery;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderTimeline;
use App\Services\Sales\CheckoutMethods;
use App\Settings\NotificationSettings;
use App\Settings\PhoneVerificationSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
    manualOrders();
});

// ------------------------------------------------------------------ DO-01: switch and permission

it('is off by default and needs orders.create together with orders.view (DO-01)', function (): void {
    manualOrders(['manual_order_enabled' => false]);
    $admin = User::factory()->admin()->create();

    expect(Gate::forUser($admin)->allows('create', Order::class))->toBeFalse()
        ->and(fn () => createManual(manualData([manualItem(sellable())]), $admin))->toThrow(AuthorizationException::class);

    manualOrders();

    expect(Gate::forUser($admin)->allows('create', Order::class))->toBeTrue()
        ->and(Gate::forUser(User::factory()->manager()->create())->allows('create', Order::class))->toBeTrue()
        ->and(Gate::forUser(staffWith(['orders.view']))->allows('create', Order::class))->toBeFalse()
        ->and(Gate::forUser(staffWith(['orders.create']))->allows('create', Order::class))->toBeFalse()
        ->and(fn () => createManual(manualData([manualItem(sellable())]), staffWith(['orders.view'])))->toThrow(AuthorizationException::class)
        ->and(Order::query()->count())->toBe(0);
});

// ------------------------------------------------------------------ DO-02: the buyer

it('takes the prices, tiers and snapshots of a found wholesale customer (DO-02, DO-04)', function (): void {
    $group = CustomerGroup::factory()->create(['name' => 'Опт']);
    $product = sellable(['base_price' => '1000.00', 'cost_price' => '600.00']);
    gpTier($product, $group, 1, '800.00');
    gpTier($product, $group, 5, '700.00');
    $customer = Customer::factory()->inGroup($group)->create(['phone' => '+79005550000']);
    CustomerAddress::factory()->create(['customer_id' => $customer->id]);

    $order = createManual(manualData([manualItem($product, 5)], [
        'customerId' => $customer->id,
        // A price group typed into the form is ignored for a found customer.
        'groupId' => CustomerGroup::retail()->id,
    ]));
    $item = $order->items->first();

    expect($order->customer_id)->toBe($customer->id)
        ->and($order->customer_group_id)->toBe($group->id)
        ->and($order->customer_group_name)->toBe('Опт')
        ->and($order->payer_snapshot)->toBe(['company' => null])
        ->and($item->price)->toBe('700.00')
        ->and($item->price_source)->not->toBe(PriceSource::Manual)
        ->and($item->tier_min_qty)->toBe(5)
        ->and($item->cost_price)->toBe('600.00')
        ->and($order->total)->toBe('3500.00')
        // DO-02: the order is in the cabinet of the customer.
        ->and(Order::query()->where('customer_id', $customer->id)->whereKey($order->id)->exists())->toBeTrue()
        ->and(Gate::forUser($customer)->allows('viewAsCustomer', $order))->toBeTrue();
});

it('creates a guest order at guest prices without an account (DO-02)', function (): void {
    $product = sellable(['base_price' => '1000.00']);
    $order = createManual(manualData([manualItem($product, 2)]));

    expect($order->customer_id)->toBeNull()
        ->and($order->customer_group_id)->toBeNull()
        ->and($order->customer_group_name)->toBeNull()
        ->and($order->customer_phone)->toBe('+79001234567')
        ->and($order->total)->toBe('2000.00')
        ->and(Customer::query()->count())->toBe(0);
});

it('lets only orders.edit_prices pick the price group of a new buyer (DO-02)', function (): void {
    $group = CustomerGroup::factory()->create(['name' => 'Опт']);
    $product = sellable();
    gpTier($product, $group, 1, '900.00');
    $data = manualData([manualItem($product)], ['groupId' => $group->id]);

    expect(fn () => createManual($data, staffWith(['orders.view', 'orders.create'])))->toThrow(AuthorizationException::class);

    $order = createManual($data);

    expect($order->customer_group_id)->toBe($group->id)
        ->and($order->customer_group_name)->toBe('Опт')
        ->and($order->total)->toBe('900.00');
});

it('refuses a blocked or anonymized customer and one chosen without customers.view (DO-02)', function (): void {
    $blocked = Customer::factory()->blocked()->create();
    $product = sellable();

    expect(fn () => createManual(manualData([manualItem($product)], ['customerId' => $blocked->id])))->toThrow(SalesException::class)
        ->and(fn () => createManual(
            manualData([manualItem($product)], ['customerId' => Customer::factory()->create()->id]),
            staffWith(['orders.view', 'orders.create']),
        ))->toThrow(AuthorizationException::class)
        ->and(Order::query()->count())->toBe(0);
});

// ------------------------------------------------------------------ DO-03: channel, source, creator

it('sets the manual channel, the source, the creator and the responsible manager (DO-03)', function (): void {
    $actor = User::factory()->manager()->create();
    $order = createManual(manualData([manualItem(sellable())], ['source' => 'Мессенджер']), $actor);

    expect($order->channel)->toBe(OrderChannel::Manual)
        ->and($order->type)->toBe(OrderType::Order)
        ->and($order->manual_source)->toBe('Мессенджер')
        ->and($order->created_by_user_id)->toBe($actor->id)
        ->and($order->manager_id)->toBe($actor->id)
        ->and($order->utm_source)->toBeNull()
        ->and($order->promo_link_id)->toBeNull()
        ->and($order->telegram_account_id)->toBeNull()
        ->and(app(OrderChannelResolver::class)->resolve('manual'))->toBe(OrderChannel::Web);

    $query = OrderQuery::apply(Order::query(), ['channel' => 'manual']);
    expect($query->pluck('orders.id')->all())->toBe([$order->id])
        ->and(fn () => createManual(manualData([manualItem(sellable())], ['source' => 'Чужое'])))->toThrow(SalesException::class);
});

// ------------------------------------------------------------------ DO-04: positions

it('needs orders.edit_prices for a typed price, a discount or a price on request (DO-04)', function (): void {
    $product = sellable();
    $request = sellable(['price_on_request' => true]);
    $clerk = staffWith(['orders.view', 'orders.create']);

    expect(fn () => createManual(manualData([manualItem($product, 1, 50000)]), $clerk))->toThrow(AuthorizationException::class)
        ->and(fn () => createManual(manualData([manualItem($product)], ['manualDiscount' => 100]), $clerk))->toThrow(AuthorizationException::class)
        ->and(fn () => createManual(manualData([manualItem($request)]), $clerk))->toThrow(AuthorizationException::class)
        ->and(fn () => createManual(manualData([manualItem($request, 1, 100000)]), $clerk))->toThrow(AuthorizationException::class)
        ->and(Order::query()->count())->toBe(0);

    $order = createManual(manualData([manualItem($product, 2, 45050)], ['manualDiscount' => 1001]));

    expect($order->items->first()->price)->toBe('450.50')
        ->and($order->items->first()->price_source)->toBe(PriceSource::Manual)
        ->and($order->items_total)->toBe('901.00')
        ->and($order->manual_discount)->toBe('10.01')
        ->and($order->total)->toBe('890.99');
});

it('merges equal positions and warns about the mode, the minimum and the purchase price (DO-04, DO-09)', function (): void {
    sales(['min_order_amount' => 1000000]);
    $product = sellable(['sales_mode' => SalesMode::Showcase, 'cost_price' => '900.00']);
    $data = manualData([manualItem($product, 1, 50000), manualItem($product, 2)]);
    $admin = User::factory()->admin()->create();

    $plan = app(OrderEditor::class)->previewManual($data, $admin);

    expect($plan->lines)->toHaveCount(1)
        ->and($plan->lines[0]->qty)->toBe(3)
        ->and(implode(' ', $plan->warnings))->toContain('Витрина', 'минимальной', 'ниже закупочной')
        ->and(Order::query()->count())->toBe(0)
        ->and($product->fresh()->stock_qty)->toBe(10);

    // The purchase price is not shown without the price right.
    $clerk = app(OrderEditor::class)->previewManual(manualData([manualItem($product)]), staffWith(['orders.view', 'orders.create']));
    expect(implode(' ', $clerk->warnings))->not->toContain('закупочной')
        ->and(createManual(manualData([manualItem($product)]))->exists)->toBeTrue();
});

// ------------------------------------------------------------------ DO-05: promo code

it('applies a promo code, counts it, limits it per customer and returns it on cancel (DO-05)', function (): void {
    $product = sellable(['base_price' => '1000.00']);
    $code = PromoCode::factory()->percent(10)->forGroups(guestGroup())->create(['per_customer_limit' => 1]);

    $order = createManual(manualData([manualItem($product, 2)], ['promoCode' => mb_strtolower($code->code)]));

    expect($order->promo_code)->toBe($code->code)
        ->and($order->promo_code_id)->toBe($code->id)
        ->and($order->promo_discount)->toBe('200.00')
        ->and($order->items->first()->promo_discount)->toBe('200.00')
        ->and($order->total)->toBe('1800.00')
        ->and($code->fresh()->usage_count)->toBe(1)
        ->and(PromoRedemption::query()->where('order_id', $order->id)->value('discount_amount'))->toEqual('200.00')
        // The same contacts have used their one application: refused, nothing is taken.
        ->and(fn () => createManual(manualData([manualItem($product)], ['promoCode' => $code->code])))->toThrow(SalesException::class)
        ->and($product->fresh()->stock_qty)->toBe(8)
        ->and($code->fresh()->usage_count)->toBe(1);

    app(OrderService::class)->changeStatus($order, OrderStatus::Cancelled, User::factory()->admin()->create());

    expect($code->fresh()->usage_count)->toBe(0)
        ->and($product->fresh()->stock_qty)->toBe(10);
});

it('refuses an expired code and zeroes the delivery for a free delivery code (DO-05)', function (): void {
    $product = sellable(['base_price' => '1000.00']);
    $expired = PromoCode::factory()->percent(10)->forGroups(guestGroup())->create(['ends_at' => now()->subDay()]);
    $free = PromoCode::factory()->freeDelivery()->forGroups(guestGroup())->create();

    expect(fn () => createManual(manualData([manualItem($product)], ['promoCode' => $expired->code])))->toThrow(SalesException::class)
        ->and(Order::query()->count())->toBe(0)
        ->and($product->fresh()->stock_qty)->toBe(10);

    $order = createManual(manualData([manualItem($product)], [
        'promoCode' => $free->code,
        'deliveryMethod' => 'kurerskaia-dostavka',
        'deliveryPrice' => 45000,
        'deliveryAddress' => 'ул. Примерная, 1',
    ]));

    expect($order->delivery_price)->toBe('0.00')->and($order->total)->toBe('1000.00');
});

// ------------------------------------------------------------------ DO-06: delivery, payment, comments

it('takes the delivery price by the rules or as typed and requires the address (DO-06)', function (): void {
    $courier = app(CheckoutMethods::class)->allDeliveries()[1];
    $product = sellable(['base_price' => '1000.00', 'stock_qty' => 100]);
    $base = ['deliveryMethod' => $courier->key, 'deliveryAddress' => 'ул. Примерная, 1'];

    $byRule = createManual(manualData([manualItem($product)], $base));
    $free = createManual(manualData([manualItem($product, 5)], $base));
    $typed = createManual(manualData([manualItem($product)], $base + ['deliveryPrice' => 12345, 'paymentMethod' => 'nalicnymi-pri-polucenii', 'customerComment' => 'звонить', 'managerComment' => 'наш', 'desiredDate' => now()->addDay()]));

    expect($byRule->delivery_price)->toBe('300.00')
        ->and($byRule->total)->toBe('1300.00')
        ->and($free->delivery_price)->toBe('0.00')
        ->and($typed->total)->toBe('1123.45')
        ->and($typed->payment_method)->toBe('Наличными при получении')
        ->and($typed->customer_comment)->toBe('звонить')
        ->and($typed->manager_comment)->toBe('наш')
        ->and($typed->desired_date?->isTomorrow())->toBeTrue()
        ->and(fn () => createManual(manualData([manualItem($product)], ['deliveryMethod' => $courier->key])))->toThrow(SalesException::class)
        ->and(fn () => createManual(manualData([manualItem($product)], ['deliveryMethod' => 'net-takogo'])))->toThrow(SalesException::class)
        ->and(fn () => createManual(manualData([manualItem($product)], ['deliveryMethod' => null])))->toThrow(SalesException::class);
});

// ------------------------------------------------------------------ DO-07: consent

it('never creates an order without consent and stores how it was given (DO-07, NF-85)', function (): void {
    $product = sellable();

    expect(fn () => createManual(manualData([manualItem($product)], ['consent' => false])))->toThrow(SalesException::class)
        ->and(fn () => createManual(manualData([manualItem($product)], ['consentSource' => null])))->toThrow(SalesException::class)
        ->and(fn () => createManual(manualData([manualItem($product)], ['consentSource' => ConsentSource::Form])))->toThrow(SalesException::class)
        ->and(Order::query()->count())->toBe(0);

    $this->freezeSecond();
    $order = createManual(manualData([manualItem($product)], ['consentSource' => ConsentSource::InPerson]));

    expect($order->consent_source)->toBe(ConsentSource::InPerson)
        ->and($order->consent_ip)->toBe('0.0.0.0')
        ->and($order->user_agent)->toBeNull()
        ->and($order->consent_at->equalTo(now()))->toBeTrue();
});

// ------------------------------------------------------------------ DO-08: age and phone

it('needs the age box for restricted products (DO-08)', function (): void {
    ageGate();
    $product = sellable(['age_restriction' => AgeRestriction::Age18]);

    expect(fn () => createManual(manualData([manualItem($product)])))->toThrow(SalesException::class)
        ->and($product->fresh()->stock_qty)->toBe(10);

    $order = createManual(manualData([manualItem($product)], ['ageConfirmed' => true]));
    expect($order->age_confirmed_level)->toBe(AgeRestriction::Age18);
});

it('never runs phone verification and keeps it only for the verified number of the customer (DO-08)', function (): void {
    setSettings(PhoneVerificationSettings::class, ['registration_mode' => 'required']);
    $customer = Customer::factory()->create(['phone' => '+79001234567']);
    $customer->forceFill(['phone_verified_at' => now()])->save();
    $product = sellable();

    $same = createManual(manualData([manualItem($product)], ['customerId' => $customer->id]));
    $other = createManual(manualData([manualItem($product)], ['customerId' => $customer->id, 'customerPhone' => '+7 900 000-00-01']));
    $guest = createManual(manualData([manualItem($product)]));

    expect([$same->phone_verified, $other->phone_verified, $guest->phone_verified])->toBe([true, false, false]);
});

// ------------------------------------------------------------------ DO-09: pipeline, stock, history, journal

it('takes the stock once, refuses a shortage or back-orders by the setting (DO-09)', function (): void {
    $product = sellable(['stock_qty' => 3]);

    expect(fn () => createManual(manualData([manualItem($product, 4)])))->toThrow(SalesException::class)
        ->and($product->fresh()->stock_qty)->toBe(3)
        ->and(Order::query()->count())->toBe(0);

    $order = createManual(manualData([manualItem($product, 2)]));
    expect($product->fresh()->stock_qty)->toBe(1)
        ->and($order->stock_applied)->toBeTrue()
        ->and($order->items->first()->stock_applied_qty)->toBe(2);

    sales(['allow_backorder' => true]);
    $back = createManual(manualData([manualItem($product, 5)]));
    expect($back->items->first()->stock_applied_qty)->toBe(1)
        ->and($product->fresh()->stock_qty)->toBe(0);

    app(OrderService::class)->changeStatus($order, OrderStatus::Cancelled, User::factory()->admin()->create());
    expect($product->fresh()->stock_qty)->toBe(2);

    sales(['stock_tracking' => false]);
    $untracked = createManual(manualData([manualItem($product, 50)]));
    expect($untracked->stock_applied)->toBeFalse()->and($product->fresh()->stock_qty)->toBe(2);
});

it('numbers from the common counter and writes history, timeline, journal and the report event (DO-09, DO-12)', function (): void {
    Event::fake([OrderChangedForReports::class, OrderCreated::class]);
    $actor = User::factory()->admin()->create();
    $product = sellable();

    $first = createManual(manualData([manualItem($product)]), $actor);
    $second = createManual(manualData([manualItem($product)], ['source' => null]), $actor);

    expect($first->number)->toStartWith('Z-')
        ->and((int) substr($second->number, 2))->toBe((int) substr($first->number, 2) + 1)
        ->and($first->version)->toBe(1);

    $history = OrderStatusHistory::query()->where('order_id', $first->id)->sole();
    expect($history->comment)->toBe('Создан вручную (Телефон)')
        ->and($history->user_id)->toBe($actor->id)
        ->and(OrderStatusHistory::query()->where('order_id', $second->id)->value('comment'))->toBe('Создан вручную')
        ->and(app(OrderTimeline::class)->for($first)[0]['text'])->toContain('(Создан вручную)');

    $entry = AdminAuditEntry::query()->where('action', AuditAction::OrderCreatedManually->value)->where('subject_id', $first->id)->sole();
    expect($entry->user_id)->toBe($actor->id)
        ->and($entry->data)->toBe(['number' => $first->number, 'consent_source' => 'verbal'])
        ->and(json_encode($entry->data))->not->toContain('900');

    Event::assertDispatchedTimes(OrderChangedForReports::class, 2);
    Event::assertNotDispatched(OrderCreated::class);
});

// ------------------------------------------------------------------ DO-10: double save, status

it('creates one order for a repeated save of the same page (DO-10)', function (): void {
    $product = sellable(['stock_qty' => 5]);
    $actor = User::factory()->admin()->create();
    $data = manualData([manualItem($product, 2)]);

    $first = createManual($data, $actor);
    $again = createManual($data, $actor);

    expect($again->id)->toBe($first->id)
        ->and(Order::query()->count())->toBe(1)
        ->and($product->fresh()->stock_qty)->toBe(3)
        ->and(fn () => createManual($data))->toThrow(SalesException::class)
        ->and(fn () => createManual($data->with(['uuid' => 'not-a-uuid']), $actor))->toThrow(SalesException::class);
});

it('confirms the order at once by the setting with one customer notification (DO-10)', function (): void {
    manualOrders(['manual_order_status' => OrderStatus::Confirmed]);
    notif(['notify_customer_new' => true, 'notify_customer_status' => true]);
    Queue::fake();
    $customer = Customer::factory()->create();
    $events = [];
    Event::listen(OrderStatusChanged::class, function (OrderStatusChanged $event) use (&$events): void {
        $events[] = [$event->to, $event->quiet];
    });

    $order = createManual(manualData([manualItem(sellable())], ['customerId' => $customer->id, 'notifyCustomer' => true]));

    expect($order->status)->toBe(OrderStatus::Confirmed)
        ->and($order->version)->toBe(2)
        ->and(OrderStatusHistory::query()->where('order_id', $order->id)->count())->toBe(2)
        ->and($events)->toBe([[OrderStatus::Confirmed, true]])
        ->and(CustomerNotification::query()->pluck('type')->all())->toHaveCount(1);

    Queue::assertPushed(SendMailNotification::class, 1);
    Queue::assertNotPushed(SendOrderNotifications::class);
});

// ------------------------------------------------------------------ DO-11: notifications

it('tells the customer by mail, Telegram and the cabinet only when ticked (DO-11)', function (): void {
    notif();
    connectTelegramBot();
    Queue::fake();
    $customer = Customer::factory()->create();
    $account = TelegramAccount::factory()->chatStarted()->create();
    $account->forceFill(['customer_id' => $customer->id])->save();

    $silent = createManual(manualData([manualItem(sellable())], ['customerId' => $customer->id, 'notifyCustomer' => false]));

    Queue::assertNothingPushed();
    expect(CustomerNotification::query()->count())->toBe(0)
        ->and(TelegramMessage::query()->where('order_id', $silent->id)->count())->toBe(0);

    $order = createManual(manualData([manualItem(sellable())], ['customerId' => $customer->id, 'notifyCustomer' => true]));

    Queue::assertPushed(SendMailNotification::class, fn (SendMailNotification $job): bool => $job->orderId === $order->id && $job->kind === SendMailNotification::CUSTOMER_PLACED);
    Queue::assertNotPushed(SendOrderNotifications::class);
    expect(CustomerNotification::query()->sole()->type)->toBe(CustomerNotificationType::OrderCreated->value)
        ->and(TelegramMessage::query()->where('order_id', $order->id)->count())->toBe(1);
});

it('sends no mail without an address or with the customer mail switched off (DO-11)', function (): void {
    notif(['notify_customer_new' => false]);
    Queue::fake();

    createManual(manualData([manualItem(sellable())], ['notifyCustomer' => true]));
    notif(['notify_customer_new' => true]);
    createManual(manualData([manualItem(sellable())], ['notifyCustomer' => true, 'customerEmail' => null]));

    Queue::assertNotPushed(SendMailNotification::class);
});

it('tells the shop only when the setting asks, and never mails the customer twice (DO-11)', function (): void {
    notif();
    manualOrders(['manual_notify_shop' => true]);
    Queue::fake();

    $order = createManual(manualData([manualItem(sellable())]));

    Queue::assertPushed(SendOrderNotifications::class, fn (SendOrderNotifications $job): bool => $job->orderId === $order->id && $job->event === SendOrderNotifications::EVENT_CREATED_SHOP);

    Mail::fake();
    (new SendOrderNotifications($order->id, SendOrderNotifications::EVENT_CREATED_SHOP))->handle(app(NotificationSettings::class), app(TelegramNotifier::class));

    Queue::assertPushed(SendMailNotification::class, fn (SendMailNotification $job): bool => $job->kind === SendMailNotification::SHOP_NEW);
    Queue::assertNotPushed(SendMailNotification::class, fn (SendMailNotification $job): bool => $job->kind === SendMailNotification::CUSTOMER_PLACED);
});
