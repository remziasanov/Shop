<?php

declare(strict_types=1);

use App\Enums\DiscountRuleType;
use App\Enums\PriceSource;
use App\Enums\PromoType;
use App\Enums\ReportDimension;
use App\Models\CartItem;
use App\Models\CustomerGroup;
use App\Models\Order;
use App\Models\PriceListItem;
use App\Models\PromoCode;
use App\Models\User;
use App\Services\Access\ViewerContext;
use App\Services\Cart\CartPricing;
use App\Services\Cart\CartService;
use App\Services\Discounts\DiscountRuleRepository;
use App\Services\Export\OrdersExporter;
use App\Services\Orders\OrderEditor;
use App\Services\Pricing\PriceListBuilder;
use App\Services\Reports\ReportPeriod;
use App\Services\Reports\SalesReportBuilder;
use App\Services\Reports\SalesReportQuery;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    $this->withoutVite();
    resetFormGuard();
    sales(['stock_tracking' => false, 'min_order_amount' => 0]);
    contractsOn();
    $this->group = CustomerGroup::factory()->discount(10)->create();
    $this->product = sellable(['name' => 'Лампа', 'base_price' => '1000.00']);
    $this->other = sellable(['name' => 'Стол', 'base_price' => '1000.00']);
    $this->customer = makeCustomer(['customer_group_id' => $this->group->id]);
    $this->list = contractList([[$this->product, 1, '600.00']], $this->customer, ['name' => 'Договор Ромашка']);
    promoSignIn($this, $this->customer);
});

function contractOrder(array $products, int $qty = 1): Order
{
    $cart = promoCart($products[0], $qty);

    foreach (array_slice($products, 1) as $product) {
        CartItem::factory()->forProduct($product, $qty)->create(['cart_id' => $cart->id]);
    }

    app(CartService::class)->acknowledgePrices($cart);

    return promoCheckout($cart);
}

it('snapshots the contract price, its source, list and tier in the order line (CP-10)', function (): void {
    PriceListItem::factory()->create(['price_list_id' => $this->list->id, 'product_id' => $this->product->id, 'min_qty' => 5, 'price' => '550.00']);
    $order = contractOrder([$this->product, $this->other], 5);
    [$contract, $plain] = $order->items()->orderBy('id')->get()->all();

    expect($contract->price)->toBe('550.00')->and($contract->price_source)->toBe(PriceSource::Contract)
        ->and($contract->price_list_id)->toBe($this->list->id)->and($contract->price_list_name)->toBe('Договор Ромашка')
        ->and($contract->tier_min_qty)->toBe(5)->and($contract->retail_price)->toBe('1000.00')
        ->and($contract->priceSourceName())->toBe('По договору: Договор Ромашка')
        ->and($plain->price)->toBe('900.00')->and($plain->price_source)->toBe(PriceSource::GroupDiscount)->and($plain->price_list_id)->toBeNull()
        ->and($order->total)->toBe('7250.00');

    $this->list->delete();
    expect($contract->fresh()->price_list_id)->toBeNull()->and($contract->fresh()->price_list_name)->toBe('Договор Ромашка')
        ->and($contract->fresh()->price)->toBe('550.00');
});

it('treats a contract position as discounted for promo codes, both flag values (CP-04)', function (bool $applies): void {
    $code = PromoCode::factory()->create(['code' => 'TEN', 'type' => PromoType::Percent, 'value' => '10.00', 'applies_to_discounted' => $applies, 'stackable_with_promotions' => true]);
    $code->groups()->sync([$this->group->id]);
    $cart = promoCart($this->product, 1, 'TEN');
    CartItem::factory()->forProduct($this->other)->create(['cart_id' => $cart->id]);
    $summary = app(CartService::class)->summary($cart);
    $pricing = app(CartPricing::class)->for($cart, $summary);

    // 90 of 900 from the plain line; 60 of 600 only when the code works on discounted positions.
    expect($pricing->promo?->discount)->toBe($applies ? 15_000 : 9_000);
})->with([true, false]);

it('keeps the automatic discount off a contract position unless the rule allows discounted ones (CP-04)', function (bool $applies): void {
    discountsOn();
    discountRule(['type' => DiscountRuleType::Percent, 'value' => '10.00', 'applies_to_discounted' => $applies], [], [$this->group->id]);
    $cart = promoCart($this->product);
    $summary = app(CartService::class)->summary($cart);
    $pricing = app(CartPricing::class)->for($cart, $summary);

    expect($pricing->discounts->total())->toBe($applies ? 6_000 : 0);
})->with([true, false]);

it('keeps the contract discounted flag in the order editor and prices a manual order by the buyer (CP-05)', function (): void {
    $admin = User::factory()->admin()->create();
    $editor = app(OrderEditor::class);
    $order = contractOrder([$this->product]);
    expect($editor->listPrice($order, $this->other->id, null, 1))->toBe(90_000)
        ->and($editor->listPrice($order, $this->product->id, null, 1))->toBe(60_000);

    manualOrders();
    $manual = createManual(manualData([manualItem($this->product, 2)], ['customerId' => $this->customer->id]), $admin);
    $line = $manual->items()->sole();

    expect($line->price)->toBe('600.00')->and($line->price_source)->toBe(PriceSource::Contract)->and($line->price_list_name)->toBe('Договор Ромашка');
});

it('reports the sales at contract prices and writes the source column of the export (CP-10)', function (): void {
    $order = contractOrder([$this->product, $this->other]);
    app(SalesReportBuilder::class)->recalculate($order->created_at->toDateString());
    $period = ReportPeriod::make('today');
    $rows = app(SalesReportQuery::class)->rows(ReportDimension::PriceSource, $period);

    expect($rows)->toHaveCount(1)->and($rows[0]['label'])->toBe('По договору: Договор Ромашка')->and($rows[0]['metrics']['revenue'])->toBe(60_000);

    $path = tempnam(sys_get_temp_dir(), 'o').'.xlsx';
    app(OrdersExporter::class)->export([], $path);
    $rows = xlsxRows($path);

    expect($rows[0])->toContain('Источник цены')->and(array_merge(...$rows))->toContain('По договору: Договор Ромашка');
});

it('leaves the group price list without contract prices (CG-17, CP-05)', function (): void {
    app(ViewerContext::class)->beginRequest();
    expect(app(ViewerContext::class)->group()->contractList)->not->toBeNull();
    $builder = app(PriceListBuilder::class);
    $group = CustomerGroup::query()->findOrFail($this->group->id);
    $builder->buildNow($group);
    $rows = xlsxRows(Storage::disk(PriceListBuilder::DISK)->path($builder->path($group)));

    expect(json_encode($rows))->not->toContain('600');
});

it('gives «Купите вместе» no discount on a contract position unless the rule allows discounted ones (CP-04)', function (bool $applies): void {
    discountsOn();
    togetherOn();
    $rule = togetherRule($this->other, [$this->product], ['applies_to_discounted' => $applies]);
    $rule->groups()->sync([$this->group->id]);
    app(DiscountRuleRepository::class)->bump();
    $cart = promoCart($this->other);
    CartItem::factory()->forProduct($this->product)->create(['cart_id' => $cart->id]);
    $pricing = app(CartPricing::class)->for($cart, app(CartService::class)->summary($cart));

    // 20 % of the contract price of 600.
    expect($pricing->discounts->total())->toBe($applies ? 12_000 : 0);
})->with([true, false]);
