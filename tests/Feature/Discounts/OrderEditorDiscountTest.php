<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/order_edit.php';

use App\Enums\DiscountFloor;
use App\Enums\DiscountRuleType;
use App\Enums\OrderChangeKind;
use App\Enums\OrderStatus;
use App\Filament\Resources\Orders\Pages\EditOrderContents;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\OrderChange;
use App\Models\OrderDiscount;
use App\Models\Product;
use App\Models\User;
use App\Services\Orders\EditData;
use App\Services\Orders\EditItem;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderService;
use App\Settings\NotificationSettings;
use App\Support\OrderDiscountLines;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

/**
 * DS-19, DS-20: the order editor and the manual order.
 */
beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
    $this->data = scenario38();
});

function placedOrder(Product $socks, Product $shirt, ?string $code = null): Order
{
    $cart = Cart::factory()->create();
    CartItem::factory()->forProduct($socks, 3)->create(['cart_id' => $cart->id]);
    CartItem::factory()->forProduct($shirt, 3)->create(['cart_id' => $cart->id]);
    $cart->forceFill(['promo_code' => $code])->save();

    return promoCheckout($cart)->load(['items', 'discounts']);
}

it('keeps the amounts when only the contacts change (DS-19)', function (): void {
    $order = placedOrder($this->data['socks'], $this->data['shirt']);
    $result = saveEdit($order, editData($order, ['customerName' => 'Пётр Петров']));
    $order->refresh()->load(['items', 'discounts']);

    expect($result->changed)->toBeTrue()
        ->and($order->auto_discount)->toBe('847.00')
        ->and($order->total)->toBe('5873.00')
        ->and($order->discounts->pluck('amount')->all())->toBe(['250.00', '597.00']);
});

it('recalculates the rules of the order on new items, though they are switched off, and attaches no new ones (DS-19)', function (): void {
    ['socks' => $socks, 'shirt' => $shirt, 'percent' => $percent, 'nth' => $nth] = $this->data;
    $order = placedOrder($socks, $shirt);
    $percent->forceFill(['is_active' => false, 'ends_at' => now()->subDay()])->save();
    $nth->forceFill(['is_active' => false])->save();
    discountsOn(enabled: false);

    $preview = app(OrderEditor::class)->preview($order->id, withQty($order, $shirt, 2), User::factory()->admin()->create());
    expect($preview->oldAutoDiscount)->toBe(84700)->and($preview->autoDiscount)->toBe(25000);

    saveEdit($order, withQty($order, $shirt, 2));
    $order->refresh()->load(['items', 'discounts']);

    // 4730 ₽ is below the «−10 %» threshold: its row stays with zero; «−300» was never on this order.
    expect($order->auto_discount)->toBe('250.00')
        ->and($order->items_total)->toBe('4730.00')
        ->and($order->total)->toBe('4480.00')
        ->and($order->discounts->pluck('amount')->all())->toBe(['250.00', '0.00'])
        ->and(OrderChange::query()->where('order_id', $order->id)->where('field', 'auto_discount')->where('kind', OrderChangeKind::Discount)->value('new_value'))->toBe('250.00');

    // The rule comes back when the composition fits again.
    saveEdit($order, withQty($order, $shirt, 3));
    expect($order->refresh()->auto_discount)->toBe('847.00')->and($order->total)->toBe('5873.00');
});

it('takes a position with a manager price out of the discounts (DS-07, DS-19)', function (): void {
    ['socks' => $socks, 'shirt' => $shirt] = $this->data;
    $order = placedOrder($socks, $shirt);
    $data = editData($order);
    $items = array_map(fn (EditItem $item): EditItem => $item->itemId === $order->items->firstWhere('product_id', $shirt->id)->id
        ? new EditItem($item->itemId, null, null, 3, 180000) : $item, $data->items);
    saveEdit($order, $data->with(['items' => $items]));
    $order->refresh()->load('items');

    expect($order->items->firstWhere('product_id', $shirt->id)->auto_discount)->toBe('0.00')
        ->and($order->auto_discount)->toBe('250.00');
});

it('switches the discounts off and on again with the checkbox, only for those who change prices (DS-19)', function (): void {
    ['socks' => $socks, 'shirt' => $shirt] = $this->data;
    $order = placedOrder($socks, $shirt);

    saveEdit($order, editData($order, ['autoDiscounts' => false]));
    $order->refresh()->load(['discounts']);
    expect($order->auto_discount)->toBe('0.00')->and($order->total)->toBe('6720.00')->and($order->auto_discount_disabled)->toBeTrue()
        ->and($order->discounts->pluck('amount')->all())->toBe(['0.00', '0.00']);

    // An item change while off keeps it off.
    saveEdit($order, withQty($order, $shirt, 2));
    expect($order->refresh()->auto_discount)->toBe('0.00');

    saveEdit($order, editData($order, ['autoDiscounts' => true]));
    expect($order->refresh()->auto_discount)->toBe('250.00')->and($order->auto_discount_disabled)->toBeFalse();

    $manager = User::factory()->manager()->create();
    expect(fn () => saveEdit($order, editData($order, ['autoDiscounts' => false]), $manager))->toThrow(AuthorizationException::class);
});

it('recalculates an applied promo code from the new remainders and keeps the variant (DS-19)', function (): void {
    ['socks' => $socks, 'shirt' => $shirt] = $this->data;
    $order = placedOrder($socks, $shirt, 'SPRING10');
    expect($order->total)->toBe('5778.00');

    saveEdit($order, withQty($order, $shirt, 2));
    $order->refresh()->load('items');

    // −300 (33.48… of the lines) and 10 % of the remainders 4430 ₽ = 443.
    expect($order->auto_discount)->toBe('300.00')
        ->and($order->promo_discount)->toBe('443.00')
        ->and($order->total)->toBe('3987.00');
});

it('counts the three discounts together in the big discount warning (DS-19)', function (): void {
    $settings = app(NotificationSettings::class);
    $settings->order_discount_warning_percent = 10;
    $settings->save();
    ['socks' => $socks, 'shirt' => $shirt] = $this->data;
    $order = placedOrder($socks, $shirt);

    $plan = app(OrderEditor::class)->preview($order->id, withQty($order, $shirt, 4), User::factory()->admin()->create());

    expect($plan->warnings)->toContain(__('order_edit.warnings.big_discount', ['percent' => 10]));
});

it('does not add discounts to an order without them (DS-19)', function (): void {
    discountsOn(enabled: false);
    ['shirt' => $shirt] = $this->data;
    $order = editableOrder([[$shirt, 3]]);
    discountsOn();

    saveEdit($order, withQty($order, $shirt, 4));

    expect($order->refresh()->auto_discount)->toBe('0.00')->and($order->discounts()->count())->toBe(0);
});

it('calculates a manual order for the group of the buyer on the «Вручную» channel (DS-20)', function (): void {
    manualOrders();
    ['socks' => $socks, 'shirt' => $shirt, 'percent' => $percent] = $this->data;
    $data = manualData([manualItem($socks, 3), manualItem($shirt, 3, 180000)]);
    $admin = User::factory()->admin()->create();

    $preview = app(OrderEditor::class)->previewManual($data, $admin);
    expect($preview->autoDiscount)->toBe(25000);

    $order = createManual($data, $admin)->load(['items', 'discounts']);

    // The shirt has a typed price: it takes no discount.
    expect($order->auto_discount)->toBe('250.00')
        ->and($order->total)->toBe('5900.00')
        ->and($order->discounts)->toHaveCount(1)
        ->and($order->items->firstWhere('product_id', $shirt->id)->auto_discount)->toBe('0.00');

    // A rule without «Вручную» in a non-empty channel list does not act.
    $this->data['nth']->forceFill(['channels' => ['web']])->save();
    expect(createManual(manualData([manualItem($socks, 3)]), $admin)->auto_discount)->toBe('0.00');
});

it('applies nothing to a manual order when the box is cleared or the switch is off (DS-20)', function (): void {
    manualOrders();
    ['socks' => $socks] = $this->data;

    expect(createManual(manualData([manualItem($socks, 3)], ['applyDiscounts' => false]))->auto_discount)->toBe('0.00');

    discountsOn(enabled: false);
    expect(createManual(manualData([manualItem($socks, 3)]))->auto_discount)->toBe('0.00');
});

it('does not count a losing code of a manual order and counts a winning one (DS-12, DS-20)', function (): void {
    manualOrders();
    ['socks' => $socks, 'shirt' => $shirt] = $this->data;
    $admin = User::factory()->admin()->create();
    $items = [manualItem($socks, 3), manualItem($shirt, 3)];

    $preview = app(OrderEditor::class)->previewManual(manualData($items, ['promoCode' => 'MINI5']), $admin);
    expect($preview->promoLost)->toBeTrue()->and($preview->warnings)->toContain('Промокод MINI5 не применён: автоматическая скидка выгоднее');

    $lost = createManual(manualData($items, ['promoCode' => 'MINI5']), $admin);
    expect($lost->promo_code)->toBeNull()->and($lost->total)->toBe('5873.00');

    $won = createManual(manualData($items, ['promoCode' => 'SPRING10']), $admin);
    expect($won->promo_code)->toBe('SPRING10')->and($won->total)->toBe('5778.00')->and($won->auto_discount)->toBe('300.00');
});

it('gives no discount to an order made from an inquiry (DS-19)', function (): void {
    ['shirt' => $shirt] = $this->data;
    $inquiry = Order::factory()->inquiry()->create(['status' => OrderStatus::New]);
    $inquiry->items()->create(['product_id' => $shirt->id, 'name' => $shirt->name, 'sku' => $shirt->sku, 'unit' => 'шт', 'qty' => 5, 'price' => '1990.00', 'total' => '9950.00']);
    $inquiry->load('items');
    $data = EditData::fromOrder($inquiry)->with(['items' => [new EditItem(null, $shirt->id, null, 5, null)], 'customerName' => 'Иван', 'customerPhone' => '+79001234567']);

    $order = app(OrderService::class)->createFromInquiry($inquiry, (int) $inquiry->refresh()->version, $data, User::factory()->admin()->create());

    expect($order->auto_discount)->toBe('0.00');
});

it('floors the «2+1» line at the purchase price (DS-11)', function (): void {
    discountsOn(DiscountFloor::Cost);
    ['socks' => $socks] = $this->data;
    $socks->forceFill(['cost_price' => '200.00'])->save();
    $cart = Cart::factory()->create();
    CartItem::factory()->forProduct($socks->refresh(), 3)->create(['cart_id' => $cart->id]);

    expect(promoCheckout($cart)->auto_discount)->toBe('150.00');
});

it('keeps the discounted price in the snapshot after the rule is edited or archived (DS-18)', function (): void {
    ['socks' => $socks, 'shirt' => $shirt, 'percent' => $percent] = $this->data;
    $order = placedOrder($socks, $shirt);
    $percent->forceFill(['value' => '90.00', 'public_name' => 'Другое', 'type' => DiscountRuleType::Percent, 'is_active' => false])->save();

    expect($order->refresh()->auto_discount)->toBe('847.00')->and($order->discounts[1]->name)->toBe('−10 % от 5 000 ₽');
});

it('refreshes the snapshot from the rule after a recalculation, and not otherwise (DS-19)', function (): void {
    ['socks' => $socks, 'shirt' => $shirt, 'percent' => $percent] = $this->data;
    $order = placedOrder($socks, $shirt);
    $percent->forceFill(['value' => '20.00', 'public_name' => 'Новое −20 %'])->save();

    saveEdit($order, editData($order, ['customerName' => 'Пётр Петров']));
    expect($order->refresh()->discounts()->get()[1]->name)->toBe('−10 % от 5 000 ₽');

    saveEdit($order, withQty($order, $shirt, 4));
    $row = $order->refresh()->discounts()->get()[1];

    expect($row->name)->toBe('Новое −20 %')
        ->and($row->value)->toBe('20.00')
        ->and($row->amount)->toBe('1592.00')
        ->and(OrderDiscountLines::for($order)[1]['label'])->toBe('Скидка «Новое −20 %»');

    // Switched off: the amounts go to zero, the description stays.
    $percent->forceFill(['public_name' => 'Ещё раз'])->save();
    saveEdit($order, editData($order, ['autoDiscounts' => false]));
    expect($order->discounts()->get()[1]->name)->toBe('Новое −20 %');
});

it('keeps only the row whose rule is gone and recalculates the others (DS-18, DS-19)', function (): void {
    ['socks' => $socks, 'shirt' => $shirt] = $this->data;
    $order = placedOrder($socks, $shirt);
    OrderDiscount::query()->where('order_id', $order->id)->where('position', 0)->update(['discount_rule_id' => null]);

    saveEdit($order, withQty($order, $shirt, 1));
    $order->refresh()->load(['items', 'discounts']);

    // 2 740 ₽ is below the «−10 %» threshold; the «2+1» amount stays, spread over the lines that held a discount.
    expect($order->discounts->pluck('amount')->all())->toBe(['250.00', '0.00'])
        ->and($order->auto_discount)->toBe('250.00')
        ->and($order->items->sum(fn ($item): float => (float) $item->auto_discount))->toBe(250.0)
        ->and($order->total)->toBe('2490.00');

    // The line that held it is removed: the amount moves to what is left, the invariant holds.
    $data = editData($order);
    saveEdit($order, $data->with(['items' => array_values(array_filter($data->items, fn (EditItem $item): bool => $item->itemId === $order->items->firstWhere('product_id', $shirt->id)->id))]));
    $order->refresh()->load(['items', 'discounts']);

    expect($order->auto_discount)->toBe('250.00')
        ->and($order->items->sum(fn ($item): float => (float) $item->auto_discount))->toBe(250.0)
        ->and($order->discounts->sum(fn ($row): float => (float) $row->amount))->toBe(250.0);
});

it('does not ask for the rules of an order without discounts while the feature is off (NF-89)', function (): void {
    discountsOn(enabled: false);
    ['shirt' => $shirt] = $this->data;
    $order = editableOrder([[$shirt, 2]]);
    actingAs(User::factory()->admin()->create());

    DB::enableQueryLog();
    Livewire::test(EditOrderContents::class, ['record' => $order->getRouteKey()])->assertOk();
    saveEdit($order, withQty($order, $shirt, 3));

    expect(preg_grep('/order_discounts|discount_rule/', array_column(DB::getQueryLog(), 'query')))->toBe([]);
});
