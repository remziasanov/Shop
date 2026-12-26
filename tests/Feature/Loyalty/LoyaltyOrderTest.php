<?php

declare(strict_types=1);

use App\Enums\LoyaltyOperation;
use App\Enums\SalesMode;
use App\Exceptions\CartChangedException;
use App\Exceptions\LoyaltyException;
use App\Livewire\Storefront\CheckoutForm;
use App\Models\Customer;
use App\Models\LoyaltyTransaction;
use App\Models\Order;
use App\Models\PromoCode;
use App\Models\User;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Orders\EditData;
use App\Services\Orders\EditItem;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderService;
use App\Services\Returns\ReturnService;
use App\Support\OrderTenderLines;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

require_once __DIR__.'/../../Support/sales.php';
require_once __DIR__.'/../../Support/manual_order.php';
require_once __DIR__.'/../../Support/returns.php';
require_once __DIR__.'/../../Support/warehouse.php';

beforeEach(function (): void {
    Mail::fake();
    sales(['min_order_amount' => 0]);
    pointsOn();
});

/** A placed order of two lines (1 500 ₽ and 500 ₽) paid with 180 points. */
function orderWithPoints(Customer $customer): Order
{
    givePoints($customer, 180);
    $cart = cartWith(sellable(['name' => 'Кофе', 'base_price' => '1500.00']), sellable(['name' => 'Чай', 'base_price' => '500.00']));

    return buy($customer, $cart, 180, ['shownPoints' => 180]);
}

it('refuses a checkout when the points changed since the page was shown (LP-15)', function (): void {
    $customer = Customer::factory()->create();
    givePoints($customer, 100);

    expect(fn () => buy($customer, cartWith(sellable()), 100, ['shownPoints' => 150]))
        ->toThrow(CartChangedException::class);
    expect(Order::query()->count())->toBe(0)->and(pointsAccount($customer)->balance)->toBe(100);
    expectSoundPoints($customer);
});

it('clips the wanted number in the checkout box and shows it in the total (LP-11, LP-12)', function (): void {
    $customer = Customer::factory()->create();
    givePoints($customer, 180);
    $cart = cartWith(sellable(['base_price' => '2000.00']));
    actAsBuyer($customer);
    $cart->forceFill(['customer_id' => $customer->id])->save();
    $this->withCookie('cart', $cart->token);

    Livewire::withCookie('cart', $cart->token)->test(CheckoutForm::class)
        ->assertSee(__('loyalty.box.title'))
        ->call('setPoints', 10000)
        ->assertSee(__('loyalty.order.paid'))
        ->assertSeeHtml('data-points-discount');

    expect($cart->refresh()->points_to_spend)->toBe(180);
});

it('does not combine points with a promo code when switched off (LP-13)', function (): void {
    pointsOn(['points_with_promo' => false]);
    $customer = Customer::factory()->create();
    givePoints($customer, 100);
    $code = PromoCode::factory()->create();
    $cart = cartWith(sellable(['base_price' => '1000.00']));
    $cart->forceFill(['promo_code' => $code->code, 'promo_applied_manually' => true])->save();

    expect(fn () => buy($customer, $cart, 100, ['shownPoints' => 100]))->toThrow(CartChangedException::class);
    expect(buy($customer, $cart, 100, ['shownPoints' => 0])->points_discount)->toBe('0.00');
});

it('lowers the total before the certificate pays it, in one checkout (GC-14, D-345)', function (): void {
    certificatesOn();
    $customer = Customer::factory()->create();
    givePoints($customer, 100);
    $certificate = issueCertificate(['amount' => 500000]);
    $cart = cartWith(sellable(['base_price' => '1000.00']));
    $cart->forceFill(['gift_certificate_id' => $certificate->id])->save();

    $order = buy($customer, $cart, 100, ['shownPoints' => 100, 'shownCertificate' => 90000]);

    expect($order->total)->toBe('900.00')->and($order->certificate_amount)->toBe('900.00')->and($order->points_discount)->toBe('100.00');
    expectSoundPoints($customer);
});

it('gives points back when the editor makes the order smaller and never takes more by itself (LP-17)', function (): void {
    $customer = Customer::factory()->create();
    $order = orderWithPoints($customer);
    $admin = User::factory()->admin()->create();
    $editor = app(OrderEditor::class);
    $tea = $order->items->firstWhere('name', 'Чай');

    // Only the tea is left: at most 150 points (30 % of 500).
    $data = EditData::fromOrder($order->load('items'))->with(['items' => [EditItem::fromItem($tea, 1)]]);
    $plan = $editor->preview($order->id, $data, $admin);
    expect($plan->points)->toBe(150)->and($plan->newTotal)->toBe(35000);
    $editor->apply($order->id, $order->version, $data, $admin);
    $order->refresh()->load('items');

    expect($order->points_discount)->toBe('150.00')->and($order->points_held)->toBe(150)->and($order->total)->toBe('350.00')
        ->and(pointsAccount($customer)->balance)->toBe(30);
    expectSoundPoints($customer);

    // A bigger order does not take more.
    $data = EditData::fromOrder($order)->with(['items' => [EditItem::fromItem($order->items->first(), 3)]]);
    $editor->apply($order->id, $order->version, $data, $admin);
    expect($order->refresh()->points_discount)->toBe('150.00')->and(pointsAccount($customer)->balance)->toBe(30);

    // The staff member asks for more, within the balance, and then for none.
    $data = EditData::fromOrder($order->load('items'))->with(['points' => 180]);
    $editor->apply($order->id, $order->version, $data, $admin);
    expect($order->refresh()->points_discount)->toBe('180.00')->and(pointsAccount($customer)->balance)->toBe(0);
    expect(fn () => $editor->apply($order->id, $order->version, EditData::fromOrder($order->load('items'))->with(['points' => 181]), $admin))->toThrow(LoyaltyException::class);
    $editor->apply($order->id, $order->version, EditData::fromOrder($order->load('items'))->with(['points' => 0]), $admin);
    expect($order->refresh()->points_discount)->toBe('0.00')->and($order->points_held)->toBe(0)->and(pointsAccount($customer)->balance)->toBe(180);
    expectSoundPoints($customer);
});

it('gives the points of a deleted request back once, also while points are off (LP-18, LP-01)', function (): void {
    $customer = Customer::factory()->create();
    $order = orderWithPoints($customer);
    pointsOn(['points_enabled' => false]);

    app(OrderService::class)->delete($order, User::factory()->admin()->create());

    expect(pointsAccount($customer)->balance)->toBe(180)->and(Order::withTrashed()->find($order->id)->points_held)->toBe(0);
    expectSoundPoints($customer);
});

it('keeps a completed order deletion away from the points (LP-18)', function (): void {
    $customer = Customer::factory()->create();
    $order = completeOrder(orderWithPoints($customer));
    $before = pointsAccount($customer)->only(['balance', 'pending']);
    app(OrderService::class)->delete($order, User::factory()->admin()->create());

    expect(pointsAccount($customer)->only(['balance', 'pending']))->toBe($before);
});

it('cancels a return: the points are taken again and the accrual comes back (LP-24)', function (): void {
    returnsOn();
    $admin = returnAdmin();
    $customer = Customer::factory()->create();
    $order = completeOrder(orderWithPoints($customer), $admin);
    $return = returned($order, [1 => 1], [], $admin);
    expect([$return->points_restored, $return->points_revoked])->toBe([45, 22]);

    app(ReturnService::class)->cancel($return->id, 'Ошибка', $return->refresh()->version, $admin);

    expect($order->refresh()->points_held)->toBe(180)->and($order->points_accrued)->toBe(91)
        ->and(pointsAccount($customer)->balance)->toBe(0)->and(pointsAccount($customer)->pending)->toBe(91);
    expectSoundPoints($customer);
});

it('keeps the spent points with the shop when the setting says so (LP-21)', function (): void {
    returnsOn();
    pointsOn(['points_restore_on_return' => false]);
    $admin = returnAdmin();
    $customer = Customer::factory()->create();
    $order = completeOrder(orderWithPoints($customer), $admin);
    $preview = app(ReturnService::class)->preview(draftReturn($order, [1 => 1], [], $admin));
    expect($preview['points']['kept'])->toBeTrue()->and($preview['points']['restore'])->toBe(0)->and($preview['points']['revoke'])->toBe(22);
});

it('earns nothing for a buyer blocked before the order is completed (LP-04, LP-32)', function (): void {
    $blocked = Customer::factory()->create();
    $order = buy($blocked, cartWith(sellable(['base_price' => '1000.00'])));
    $blocked->forceFill(['is_blocked' => true])->save();
    expect(completeOrder($order)->points_accrued)->toBe(0);
});

it('accrues nothing twice and nothing for orders completed while off (LP-04, LP-10)', function (): void {
    pointsOn(['points_enabled' => false]);
    $customer = Customer::factory()->create();
    $order = completeOrder(buy($customer, cartWith(sellable())));
    pointsOn();

    expect($order->points_accrued)->toBe(0)->and(LoyaltyTransaction::query()->count())->toBe(0);
});

it('empties the account of an anonymized customer and keeps returning points for the old order (NF-154)', function (): void {
    returnsOn();
    $admin = returnAdmin();
    $customer = Customer::factory()->create();
    $order = completeOrder(orderWithPoints($customer), $admin);

    app(CustomerAnonymizer::class)->anonymize($customer, $admin, 'admin');

    expect(pointsAccount($customer)->only(['balance', 'pending', 'debt']))->toBe(['balance' => 0, 'pending' => 0, 'debt' => 0])
        ->and(LoyaltyTransaction::query()->where('customer_id', $customer->id)->whereNotNull('comment')->count())->toBe(0)
        ->and(LoyaltyTransaction::query()->where('kind', LoyaltyOperation::Forfeit->value)->count())->toBe(1);
    returned($order->refresh(), [1 => 1], [], $admin);
    expect(pointsAccount($customer)->balance)->toBe(0)->and(pointsAccount($customer)->pending)->toBe(0);
    expectSoundPoints($customer);
});

it('splits the points of a returned bundle line between its components (BN-43)', function (): void {
    returnsOn();
    $admin = returnAdmin();
    require_once base_path('tests/Support/bundles.php');
    bundlesOn();
    $customer = Customer::factory()->create();
    givePoints($customer, 100);
    $bundle = makeBundle([[sellable(['name' => 'А', 'base_price' => '600.00']), 1], [sellable(['name' => 'Б', 'base_price' => '400.00']), 1]]);
    $order = completeOrder(buy($customer, cartWith($bundle), 100, ['shownPoints' => 100]), $admin);
    $item = $order->items->first();
    $lines = $item->components()->orderBy('id')->get()->map(fn ($part): array => ['order_item_id' => $item->id, 'order_item_component_id' => $part->id, 'qty' => 1])->all();
    $return = app(ReturnService::class)->create($order->id, ['reason' => 'not_suitable', 'lines' => [$lines[0]]], $admin);
    $first = postReturn($return, $admin);
    $return = app(ReturnService::class)->create($order->id, ['reason' => 'not_suitable', 'lines' => [$lines[1]]], $admin);
    $second = postReturn($return, $admin);

    expect($first->points_restored)->toBe(60)->and($second->points_restored)->toBe(40);
    expectSoundPoints($customer);
});

it('pays a mixed cart with points and a certificate in the order of D-345 (GC-14, LP-15)', function (): void {
    certificatesOn();
    sales(['reservation_via_cart' => true]);
    $customer = Customer::factory()->create();
    givePoints($customer, 100);
    $certificate = issueCertificate(['amount' => 50000]);
    $cart = cartWith(sellable(['name' => 'Заказ', 'base_price' => '1000.00']), sellable(['name' => 'Резерв', 'base_price' => '700.00', 'sales_mode' => SalesMode::Reservation]));
    $cart->forceFill(['gift_certificate_id' => $certificate->id]);
    DB::enableQueryLog();

    $order = buy($customer, $cart, 100, ['shownPoints' => 100, 'shownCertificate' => 50000]);

    $queries = collect(DB::getQueryLog())->pluck('query')->values();
    $first = fn (string $pattern): int => (int) $queries->search(fn (string $sql): bool => preg_match($pattern, $sql) === 1);
    $reservation = Order::query()->findOrFail($order->related_order_id);

    // 1 000 less 100 points = 900; the certificate pays 500 of it, 400 are due.
    expect([$order->total, $order->points_discount, $order->certificate_amount, OrderTenderLines::due($order)])->toBe(['900.00', '100.00', '500.00', 40000])
        ->and([$reservation->total, $reservation->points_discount, $reservation->certificate_amount])->toBe(['700.00', '0.00', '0.00'])
        ->and($certificate->refresh()->balance)->toBe('0.00')
        ->and(pointsAccount($customer)->balance)->toBe(0)
        // After the numbers of both parts: the certificate, then the account; the redeem, then the spend.
        ->and($first('/from [`"]gift_certificates[`"]/'))->toBeLessThan($first('/from [`"]loyalty_accounts[`"]/'))
        ->and($first('/from [`"]loyalty_accounts[`"]/'))->toBeLessThan($first('/insert into [`"]gift_certificate_transactions[`"]/'))
        ->and($first('/insert into [`"]gift_certificate_transactions[`"]/'))->toBeLessThan($first('/insert into [`"]loyalty_transactions[`"]/'))
        ->and($queries->keys()->filter(fn (int $i): bool => str_contains($queries[$i], 'order_sequences'))->max())->toBeGreaterThan(0)->toBeLessThan($first('/from [`"]loyalty_accounts[`"]/'));
    expectSoundPoints($customer);
});
