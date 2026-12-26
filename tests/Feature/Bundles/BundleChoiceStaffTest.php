<?php

declare(strict_types=1);

use App\Enums\OrderType;
use App\Enums\SalesMode;
use App\Exceptions\SalesException;
use App\Filament\Resources\Orders\Pages\CreateOrder;
use App\Filament\Resources\Orders\Pages\EditOrderContents;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\RelationManagers\VariantsRelationManager;
use App\Models\Cart;
use App\Models\Order;
use App\Models\OrderItemComponent;
use App\Models\User;
use App\Services\Bundles\BundleDoctor;
use App\Services\Cart\CartService;
use App\Services\Orders\EditData;
use App\Services\Orders\EditItem;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderItemSearch;
use App\Services\Orders\OrderService;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * BN-67, BN-64 (reorder), BN-59, NF-161 (version 3.6.1, part 2): choosable bundles in the hands of staff.
 */

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
    manualOrders();
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
});

/** A position «add this bundle with these variants». */
function choiceItem(array $set, string $size, int $qty = 1): EditItem
{
    return new EditItem(null, $set['bundle']->id, null, $qty, choice: [$set['shirt']->id => $set[$size]->id]);
}

it('adds a choosable bundle to an order, merges only the same choice and keeps the snapshot (BN-67)', function (): void {
    $set = choiceSet([5, 5, 5]);
    ['shirt' => $shirt, 'm' => $m, 'l' => $l] = $set;
    $order = app(OrderEditor::class)->createManual(manualData([choiceItem($set, 'm'), choiceItem($set, 'l'), choiceItem($set, 'm')]), $this->admin);
    $items = $order->items()->with('components')->orderBy('id')->get();

    expect($items->pluck('bundle_choice')->all())->toBe([$shirt->id.':'.$m->id, $shirt->id.':'.$l->id])
        ->and($items->pluck('qty')->all())->toBe([2, 1])
        ->and($items[0]->components[1]->variant_id)->toBe($m->id)
        ->and($items[0]->components[1]->variant_label)->toBe('Размер: M')
        ->and([$m->refresh()->stock_qty, $l->refresh()->stock_qty])->toBe([3, 4]);

    // The same choice joins the stored line, a different one does not.
    $data = EditData::fromOrder($order->load('items'));
    app(OrderEditor::class)->apply($order->id, (int) $order->version, $data->with(['items' => [...$data->items, choiceItem($set, 'l')]]), $this->admin);
    expect($order->items()->orderBy('id')->pluck('qty')->all())->toBe([2, 2])
        ->and($l->refresh()->stock_qty)->toBe(3)
        ->and(app(BundleDoctor::class)->run()['problems'])->toBe([]);

    // No stock of the chosen size, a variant of nothing, the switch off: nothing is added.
    $order->refresh()->load('items');
    $add = fn (EditItem $item) => app(OrderEditor::class)->apply($order->id, (int) $order->version, EditData::fromOrder($order)->with(['items' => [...EditData::fromOrder($order)->items, $item]]), $this->admin);
    expect(fn () => $add(choiceItem($set, 's', 6)))->toThrow(SalesException::class)
        ->and(fn () => $add(new EditItem(null, $set['bundle']->id, null, 1, choice: [$shirt->id => 999999])))->toThrow(SalesException::class);

    bundlesOn(['bundle_choice_enabled' => false]);
    expect(fn () => $add(choiceItem($set, 's')))->toThrow(SalesException::class)
        ->and(app(OrderItemSearch::class)->options('Набор'))->toBe([]);

    // Stored lines work by their snapshot whatever the switch says.
    $lines = EditData::fromOrder($order)->items;
    app(OrderEditor::class)->apply($order->id, (int) $order->version, EditData::fromOrder($order)->with(['items' => [EditItem::fromItem($order->items[0], 3)]]), $this->admin);
    expect($m->refresh()->stock_qty)->toBe(2)->and($l->refresh()->stock_qty)->toBe(5)->and($lines)->toHaveCount(2);
});

it('asks for the variants in «Создать заказ» and in the editor (BN-67)', function (): void {
    $set = choiceSet([0, 5, 5]);
    ['bundle' => $bundle, 'shirt' => $shirt, 'm' => $m, 'l' => $l] = $set;

    $create = Livewire::test(CreateOrder::class)->call('addProduct', $bundle->id.':0')->assertActionMounted('chooseBundle');
    expect($create->get('data.items'))->toBe([]);
    $create->setActionData(['variant_'.$shirt->id => $m->id])->callMountedAction();
    $create->call('addProduct', $bundle->id.':0')->setActionData(['variant_'.$shirt->id => $m->id])->callMountedAction();
    $create->call('addProduct', $bundle->id.':0')->setActionData(['variant_'.$shirt->id => $l->id])->callMountedAction();
    $rows = array_values($create->get('data.items'));

    expect(array_column($rows, 'qty'))->toBe([2, 1])
        ->and(array_column($rows, 'choice'))->toBe([$shirt->id.':'.$m->id, $shirt->id.':'.$l->id])
        ->and($rows[0]['parts'])->toContain('Футболка (Размер: M) × 1');

    $order = app(OrderEditor::class)->createManual(manualData([choiceItem($set, 'm')]), $this->admin);
    $edit = Livewire::test(EditOrderContents::class, ['record' => $order->uuid])->assertSee(__('bundles.choice.admin.row_hint'))
        ->call('addProduct', $bundle->id.':0')->assertActionMounted('chooseBundle')
        ->setActionData(['variant_'.$shirt->id => $l->id])->callMountedAction()
        ->call('save');

    expect($order->items()->orderBy('id')->pluck('bundle_choice')->all())->toBe([$shirt->id.':'.$m->id, $shirt->id.':'.$l->id]);
});

it('makes an order from a request with the choice the buyer made (BN-67)', function (): void {
    ['bundle' => $bundle, 'shirt' => $shirt, 'l' => $l, 'm' => $m] = choiceSet();
    $bundle->update(['sales_mode' => SalesMode::Inquiry]);
    $inquiry = app(OrderService::class)->createInquiry($bundle->refresh(), inquiryData(), null, [$shirt->id => $l->id]);

    Livewire::test(EditOrderContents::class, ['record' => $inquiry->uuid])->call('save');

    $order = Order::query()->where('type', OrderType::Order->value)->sole();
    expect($order->items()->sole()->bundle_choice)->toBe($shirt->id.':'.$l->id)
        ->and(OrderItemComponent::query()->where('variant_id', $l->id)->exists())->toBeTrue()
        ->and($l->refresh()->stock_qty)->toBe(4);
});

it('repeats an order with its choice and skips a choice that is gone (BN-64)', function (): void {
    ['bundle' => $bundle, 'shirt' => $shirt, 'm' => $m] = choiceSet();
    $cart = choiceCart($bundle, [$shirt->id => $m->id]);
    $order = app(OrderService::class)->createFromCart($cart, checkoutData());

    $repeat = Cart::factory()->create();
    $report = app(CartService::class)->addFromOrder($repeat, $order);
    expect($report->added)->toBe(1)->and($repeat->items()->sole()->bundle_choice)->toBe($shirt->id.':'.$m->id);

    DB::table('product_variants')->where('id', $m->id)->update(['is_active' => false]);
    $report = app(CartService::class)->addFromOrder(Cart::factory()->create(), $order);
    expect($report->added)->toBe(0)->and($report->skipped)->toBe(['Набор болельщика']);
});

it('warns wherever the last allowed variant is switched off or deleted (BN-59)', function (): void {
    ['shirt' => $shirt, 's' => $s, 'm' => $m, 'l' => $l] = choiceSet();
    $table = fn () => Livewire::test(VariantsRelationManager::class, ['ownerRecord' => $shirt->refresh(), 'pageClass' => EditProduct::class]);
    $warning = __('bundles.choice.admin.nothing_left', ['bundles' => 'Набор болельщика (FAN)']);

    $table()->callTableBulkAction('hide', [$s])->assertNotNotified($warning);
    $table()->call('updateTableColumnState', 'is_active', (string) $m->id, false)->assertNotNotified($warning);
    $table()->callTableBulkAction('hide', [$l])->assertNotified($warning);
    $table()->callTableBulkAction('activate', [$l]);
    $table()->callTableAction('delete_variant', $l)->assertNotified($warning);
});

it('reports broken choices in shop:doctor (NF-161)', function (): void {
    ['bundle' => $bundle, 'shirt' => $shirt, 'm' => $m, 'l' => $l, 'scarf' => $scarf] = choiceSet();
    $cart = choiceCart($bundle, [$shirt->id => $m->id]);
    app(OrderService::class)->createFromCart(choiceCart($bundle, [$shirt->id => $l->id]), checkoutData());
    $problems = fn (): array => app(BundleDoctor::class)->run()['problems'];
    expect($problems())->toBe([]);

    DB::table('product_variants')->where('id', $m->id)->update(['is_active' => false]);
    DB::table('order_items')->whereNotNull('bundle_choice')->update(['bundle_choice' => $shirt->id.':'.$m->id]);
    DB::table('products')->where('id', $bundle->id)->update(['bundle_has_choice' => false]);
    DB::table('cart_items')->insert(['cart_id' => $cart->id, 'product_id' => $scarf->id, 'variant_key' => 0, 'qty' => 1, 'price_at_add' => '1.00', 'bundle_choice' => '1:1']);

    expect(array_keys($problems()))->toContain('choice_flag', 'choice_snapshot', 'choice_stray', 'choice_cart');
});
