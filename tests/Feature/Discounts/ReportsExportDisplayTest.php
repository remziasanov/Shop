<?php

declare(strict_types=1);

use App\Enums\ExportType;
use App\Enums\ReportDimension;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Customer;
use App\Models\DiscountRule;
use App\Models\Order;
use App\Models\OrderDiscount;
use App\Models\ReportDailyProduct;
use App\Models\ReportDailySale;
use App\Models\User;
use App\Services\Analytics\EcommercePayload;
use App\Services\Discounts\DiscountRuleStats;
use App\Services\Export\CustomerOrdersExporter;
use App\Services\Export\ExportManager;
use App\Services\Import\ImportReader;
use App\Support\OrderDiscountLines;
use Illuminate\Support\Facades\Storage;
use Spatie\SimpleExcel\SimpleExcelReader;

/**
 * DS-21, DS-22, DS-18, DS-17: reports, exports and the places that show the discount lines.
 */
beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
});

it('adds the automatic discount to «Скидки», takes it from «Товары» and the revenue of the lines (DS-21)', function (): void {
    reportSettings();
    reportSale(
        [['price' => '1000.00', 'qty' => 1, 'auto_discount' => '100.00'], ['price' => '500.00', 'qty' => 1]],
        ['auto_discount' => '100.00', 'manual_discount' => '140.00', 'promo_discount' => '0.00', 'total' => '1260.00'],
    );
    rebuildDay();
    $totals = dayTotals();

    expect($totals['discount'])->toBe(24000)
        ->and($totals['goods'])->toBe(126000)
        ->and($totals['revenue'])->toBe(126000);

    $products = ReportDailyProduct::query()->sum('goods_total');
    expect((int) round((float) $products * 100))->toBe(126000)
        // «Без промокода» keeps the manual and the automatic discounts.
        ->and((float) ReportDailySale::query()->where('dimension', ReportDimension::Promo->value)->where('dim_key', '')->value('discount_total'))->toBe(240.0);
});

it('counts the orders, discount and revenue of a rule on the sales of RP-02 (DS-21)', function (): void {
    reportSettings();
    $rule = DiscountRule::factory()->create();

    foreach ([['confirmed', '100.00', '900.00'], ['confirmed', '50.00', '450.00'], ['cancelled', '30.00', '270.00']] as [$status, $amount, $total]) {
        $order = Order::factory()->create(['status' => $status, 'total' => $total]);
        OrderDiscount::factory()->create(['order_id' => $order->id, 'discount_rule_id' => $rule->id, 'amount' => $amount]);
    }

    $stats = app(DiscountRuleStats::class);

    expect($stats->summary($rule))->toBe(['orders' => 2, 'discount' => 15000, 'revenue' => 135000, 'average_check' => 67500])
        ->and($stats->perDay($rule))->toHaveCount(1)
        ->and($stats->since([$rule->id], now()->subDay()))->toBe([$rule->id => ['orders' => 2, 'discount' => 15000]]);
});

function discountedOrder(): Order
{
    ['socks' => $socks, 'shirt' => $shirt] = scenario38();
    $cart = Cart::factory()->create();
    CartItem::factory()->forProduct($socks, 3)->create(['cart_id' => $cart->id]);
    CartItem::factory()->forProduct($shirt, 3)->create(['cart_id' => $cart->id]);

    return promoCheckout($cart);
}

it('lists one discount line per rule from the snapshot (DS-15, DS-18)', function (): void {
    $order = discountedOrder()->refresh();

    expect(OrderDiscountLines::for($order))->toBe([
        ['label' => 'Скидка «2+1 на носки»', 'value' => '−250'."\u{00A0}".'₽'],
        ['label' => 'Скидка «−10 % от 5 000 ₽»', 'value' => '−597'."\u{00A0}".'₽'],
    ]);

    $this->get(route('order.thanks', $order->uuid))->assertOk()->assertSee('Скидка «2+1 на носки»');
});

it('sends the price after the discounts to Metrika (DS-17)', function (): void {
    $order = discountedOrder()->load('items');
    $products = app(EcommercePayload::class)->purchase($order)['purchase']['products'];

    // 750 − 250 = 500 for 3 socks, rounded down per unit.
    expect(array_column($products, 'price'))->toBe(['166.66', '1791.00']);
});

it('adds the discount columns to the export while the feature is on or the file holds discounts (DS-22)', function (): void {
    Storage::fake('local');
    $order = discountedOrder();
    $rows = function (array $params = []) {
        $export = app(ExportManager::class)->request(ExportType::Orders, $params, User::factory()->admin()->create());

        return array_values(iterator_to_array((new ImportReader)->open(Storage::disk('local')->path((string) $export->file_path), 'Обращения')));
    };

    $file = $rows();
    $header = $file[0];
    $at = fn (string $title): int => (int) array_search($title, $header, true);

    expect($header)->toContain('Автоскидка заказа', 'Автоскидка позиции', 'Правила скидок')
        ->and((float) $file[1][$at('Автоскидка заказа')])->toBe(847.0)
        ->and((float) $file[1][$at('Автоскидка позиции')])->toBe(250.0)
        ->and($file[1][$at('Правила скидок')])->toBe('2+1 на носки, −10 % от 5 000 ₽');

    // Off, but the export has an order with a discount.
    discountsOn(enabled: false);
    expect($rows()[0])->toContain('Правила скидок');

    OrderDiscount::query()->delete();
    Order::query()->whereKey($order->id)->update(['auto_discount' => 0]);
    expect($rows()[0])->not->toContain('Правила скидок');
});

it('counts the automatic discount in the order history of the customer (DS-22)', function (): void {
    $customer = Customer::factory()->create();
    Order::factory()->create(['customer_id' => $customer->id, 'total' => '90.00'])->forceFill(['auto_discount' => '10.00', 'manual_discount' => '1.00'])->save();
    $exporter = app(CustomerOrdersExporter::class);
    $path = tempnam(sys_get_temp_dir(), 'cx').'.xlsx';
    $exporter->writeXlsx($customer, ['from' => now()->subDay()->toDateString(), 'until' => now()->toDateString(), 'types' => [], 'statuses' => [], 'with_items' => false], $path);
    $sheet = SimpleExcelReader::create($path, 'xlsx')->fromSheetName('Заказы')->getRows()->all();
    unlink($path);

    expect((float) $sheet[0]['Скидка'])->toBe(11.0);
});
