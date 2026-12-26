<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Exceptions\CartChangedException;
use App\Exceptions\LoyaltyException;
use App\Livewire\Storefront\CheckoutForm;
use App\Mail\OrderStatusChangedCustomerMail;
use App\Models\Customer;
use App\Models\Order;
use App\Models\PromoCode;
use App\Models\User;
use App\Services\Loyalty\LoyaltyAudit;
use App\Services\Loyalty\LoyaltyMaintenance;
use App\Services\Orders\EditData;
use App\Services\Orders\OrderEditor;
use App\Services\Telegram\CustomerTelegramMessageBuilder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

require_once __DIR__.'/../../Support/sales.php';
require_once __DIR__.'/../../Support/manual_order.php';
require_once __DIR__.'/../../Support/returns.php';
require_once __DIR__.'/../../Support/warehouse.php';
require_once __DIR__.'/../../Support/customers.php';

beforeEach(function (): void {
    Mail::fake();
    sales(['min_order_amount' => 0]);
    pointsOn();
});

/** An order of 1 000 ₽ paid with 300 points. */
function fullyPointedOrder(Customer $customer, array $checkout = []): Order
{
    givePoints($customer, 300);

    return buy($customer, cartWith(sellable(['base_price' => '1000.00'])), 300, ['shownPoints' => 300] + $checkout);
}

it('gives back what a new manual discount leaves no goods for (LP-12, D-357)', function (): void {
    $admin = User::factory()->admin()->create();
    $customer = Customer::factory()->create();
    $order = fullyPointedOrder($customer)->load('items');
    $editor = app(OrderEditor::class);

    $data = EditData::fromOrder($order)->with(['manualDiscount' => 90000]);
    expect($editor->preview($order->id, $data, $admin)->points)->toBe(99);
    $editor->apply($order->id, $order->version, $data, $admin);
    $order->refresh()->load('items');

    expect([$order->points_discount, $order->points_held, $order->total])->toBe(['99.00', 99, '1.00'])
        ->and($order->items->sole()->points_discount)->toBe('99.00')
        ->and(pointsAccount($customer)->balance)->toBe(201);
    expectSoundPoints($customer);

    $editor->apply($order->id, $order->version, EditData::fromOrder($order)->with(['manualDiscount' => 100000]), $admin);
    expect([$order->refresh()->points_discount, $order->total])->toBe(['0.00', '0.00'])->and(pointsAccount($customer)->balance)->toBe(300);
    expectSoundPoints($customer);
});

it('never lets points pay for the delivery (LP-12)', function (): void {
    $admin = User::factory()->admin()->create();
    $customer = Customer::factory()->create();
    $order = fullyPointedOrder($customer, ['deliveryKey' => courierKey(), 'address' => 'г. Тестоград'])->load('items');

    app(OrderEditor::class)->apply($order->id, $order->version, EditData::fromOrder($order)->with(['manualDiscount' => 90000]), $admin);
    $order->refresh()->load('items');
    expect([$order->points_discount, $order->total])->toBe(['99.00', '301.00']);

    // A change of the delivery price alone moves no points.
    app(OrderEditor::class)->apply($order->id, $order->version, EditData::fromOrder($order)->with(['deliveryPrice' => 0]), $admin);
    expect([$order->refresh()->points_discount, $order->total])->toBe(['99.00', '1.00']);
    expectSoundPoints($customer);
});

it('reports points above what the goods can take in the audit (NF-152)', function (): void {
    $order = fullyPointedOrder(Customer::factory()->create());
    expect(app(LoyaltyAudit::class)->brokenOrders([$order->id]))->toBe([]);

    DB::table('orders')->where('id', $order->id)->update(['manual_discount' => '900.00']);
    expect(app(LoyaltyAudit::class)->brokenOrders([$order->id]))->toBe(['order '.$order->number]);
});

it('takes no points the checkout page did not show (LP-15)', function (): void {
    $customer = Customer::factory()->create();
    givePoints($customer, 300);
    $cart = cartWith(sellable(['base_price' => '1000.00']));
    actAsBuyer($customer);
    $cart->forceFill(['customer_id' => $customer->id, 'points_to_spend' => 200])->save();
    pointsOn(['points_enabled' => false]);
    $page = Livewire::withCookie('cart', $cart->token)->test(CheckoutForm::class)
        ->assertDontSee(__('loyalty.box.title'))
        ->set('name', 'Иван Тестов')->set('phone', '8 (900) 123-45-67')->set('email', 'ivan@example.com')->set('consent', true);

    // Switched on after the last render.
    pointsOn();
    $page->call('submit')->assertHasErrors('form');

    expect(Order::query()->count())->toBe(0)->and(pointsAccount($customer)->balance)->toBe(300);
});

it('holds staff spending to the promo and smallest sum settings (LP-12, LP-13, LP-17)', function (): void {
    manualOrders();
    $admin = User::factory()->admin()->create();
    $customer = Customer::factory()->create();
    givePoints($customer, 500);
    $code = PromoCode::factory()->create();
    $cart = cartWith(sellable(['base_price' => '1000.00']));
    $cart->forceFill(['promo_code' => $code->code, 'promo_applied_manually' => true])->save();
    $order = buy($customer, $cart, 100, ['shownPoints' => 100])->load('items');
    auth('customer')->logout();
    $editor = app(OrderEditor::class);
    $manual = manualData([manualItem(sellable(['base_price' => '1000.00']))])->with(['customerId' => $customer->id, 'points' => 100]);

    pointsOn(['points_with_promo' => false]);
    expect(fn () => $editor->apply($order->id, $order->version, EditData::fromOrder($order)->with(['points' => 200]), $admin))->toThrow(LoyaltyException::class);
    expect(fn () => $editor->createManual($manual->with(['promoCode' => $code->code]), $admin))->toThrow(LoyaltyException::class);
    // Fewer points are still allowed.
    $editor->apply($order->id, $order->version, EditData::fromOrder($order)->with(['points' => 50]), $admin);
    expect($order->refresh()->points_held)->toBe(50);

    pointsOn(['points_with_promo' => true, 'points_spend_min_order' => 5000]);
    expect(fn () => $editor->apply($order->id, $order->version, EditData::fromOrder($order->load('items'))->with(['points' => 200]), $admin))->toThrow(LoyaltyException::class);
    expect(fn () => $editor->createManual($manual, $admin))->toThrow(LoyaltyException::class);
    expectSoundPoints($customer);
});

it('spends nothing for a blocked buyer or below the smallest sum (LP-11, LP-12, LP-32)', function (): void {
    $blocked = Customer::factory()->create();
    givePoints($blocked, 100);
    $blocked->forceFill(['is_blocked' => true])->save();
    expect(fn () => buy($blocked, cartWith(sellable()), 50, ['shownPoints' => 50]))->toThrow(CartChangedException::class);
    expect(pointsAccount($blocked)->balance)->toBe(100);

    pointsOn(['points_spend_min_order' => 2000]);
    $customer = Customer::factory()->create();
    givePoints($customer, 100);
    expect(fn () => buy($customer, cartWith(sellable(['base_price' => '1000.00'])), 50, ['shownPoints' => 50]))->toThrow(CartChangedException::class);
    expect(buy($customer, cartWith(sellable(['base_price' => '2000.00'])), 50, ['shownPoints' => 50])->points_discount)->toBe('50.00');
});

it('adds several partial returns up to exactly the whole (LP-21, LP-22)', function (): void {
    returnsOn();
    pointsOn(['points_accrual_percent' => '7.35', 'points_hold_days' => 0]);
    $admin = returnAdmin();
    $customer = Customer::factory()->create();
    givePoints($customer, 101);
    $cart = cartWith(sellable(['base_price' => '333.33']), sellable(['base_price' => '1000.01']));
    $cart->items()->update(['qty' => 3]);
    $order = completeOrder(buy($customer, $cart, 101, ['shownPoints' => 101]), $admin);
    $accrued = $order->points_accrued;
    $restored = 0;
    $revoked = 0;

    foreach ([[0 => 1], [1 => 1], [0 => 1, 1 => 1], [1 => 1], [0 => 1]] as $lines) {
        $return = returned($order, $lines, [], $admin);
        $restored += $return->points_restored;
        $revoked += $return->points_revoked;
    }

    expect([$restored, $revoked])->toBe([101, $accrued])
        ->and([$order->refresh()->points_held, $order->points_accrued])->toBe([0, 0])
        ->and(pointsAccount($customer)->balance)->toBe(101);
    expectSoundPoints($customer);
});

it('stops at the time limit and goes on from there next time (NF-150)', function (): void {
    $customers = Customer::factory()->count(3)->create();

    foreach ($customers as $customer) {
        givePoints($customer, 10);
    }

    DB::table('loyalty_lots')->update(['expires_at' => now()->subDay()]);
    $maintenance = app(LoyaltyMaintenance::class);
    $balances = fn (): array => $customers->map(fn (Customer $customer): int => pointsAccount($customer)->balance)->all();

    expect($maintenance->run(microtime(true) - 1)['settled'])->toBe(1)->and($balances())->toBe([0, 10, 10])
        ->and((int) Cache::get(LoyaltyMaintenance::CURSOR_KEY))->toBe($customers[0]->id);
    expect($maintenance->run(microtime(true) - 1)['settled'])->toBe(1)->and($balances())->toBe([0, 0, 10]);
    expect($maintenance->run()['settled'])->toBe(1)->and($balances())->toBe([0, 0, 0])
        ->and((int) Cache::get(LoyaltyMaintenance::CURSOR_KEY))->toBe(0);
});

it('tells the points in the completion letter and in Telegram, with the date of the lot (LP-09)', function (): void {
    $customer = Customer::factory()->create();
    $order = completeOrder(buy($customer, cartWith(sellable(['base_price' => '2000.00']))));
    $date = now()->addDays(14)->format('d.m.Y');
    // A later change of the setting does not move the date of the lot.
    pointsOn(['points_hold_days' => 30]);
    $line = trans_choice('loyalty.order.accrued_from', 100, ['count' => 100, 'date' => $date]);

    Mail::assertSent(OrderStatusChangedCustomerMail::class, fn (OrderStatusChangedCustomerMail $mail): bool => $mail->status === OrderStatus::Completed);
    expect((new OrderStatusChangedCustomerMail($order, OrderStatus::Completed))->render())->toContain($line)
        ->and(app(CustomerTelegramMessageBuilder::class)->status($order, OrderStatus::Completed))->toContain($line);
});

it('shows nothing of the accrual in the order of the cabinet while points are off (LP-01)', function (): void {
    $customer = Customer::factory()->create();
    $order = completeOrder(buy($customer, cartWith(sellable(['base_price' => '2000.00']))));
    app('auth')->forgetGuards();
    signInCustomer($this, $customer);

    $this->get('/account/orders/'.$order->uuid)->assertOk()->assertSee('data-accrued', false);
    pointsOn(['points_enabled' => false]);
    app()->forgetScopedInstances();
    $this->get('/account/orders/'.$order->uuid)->assertOk()->assertDontSee('data-accrued', false)->assertDontSee(__('loyalty.operation.accrual'));
});
