<?php

declare(strict_types=1);

use App\Enums\CategoryAccessMode;
use App\Enums\ContractPriceMode;
use App\Enums\PriceSource;
use App\Models\Cart;
use App\Models\Category;
use App\Models\CustomerGroup;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PriceListItem;
use App\Models\ProductVariant;
use App\Services\Access\ViewerContext;
use App\Services\Cart\CartService;
use App\Services\Catalog\CatalogVersion;
use App\Services\Feeds\YmlFeedBuilder;
use App\Services\Pricing\ContractPrices;
use App\Support\Money;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('local');
    $this->withoutVite();
    resetFormGuard();
    sales(['stock_tracking' => false, 'min_order_amount' => 0]);
    contractsOn();
    $this->group = CustomerGroup::factory()->discount(10)->showRetailPrice()->create(['name' => 'Опт']);
    $this->product = sellable(['name' => 'Лампа', 'slug' => 'lampa', 'base_price' => '1000.00']);
    $this->customer = makeCustomer(['customer_group_id' => $this->group->id]);
    $this->list = contractList([[$this->product, 1, '512.34']], $this->customer);
    signInCustomer($this, $this->customer);
});

it('shows the contract price with its label on the card, the list, the cart and the checkout (CP-05, CP-09)', function (): void {
    $this->get('/product/lampa')->assertOk()->assertSee('512,34')->assertSee('Цена по договору')->assertDontSee('900 ₽')->assertDontSee('1 000 ₽');
    $this->get('/catalog/'.$this->product->category->slug)->assertOk()->assertSee('512,34')->assertSee('Цена по договору');

    app(ViewerContext::class)->beginRequest();
    $this->post('/cart/add', ['product_id' => $this->product->id, 'qty' => 2]);
    $this->get('/cart')->assertOk()->assertSee('512,34')->assertSee('Цена по договору');
    $this->get('/checkout')->assertOk()->assertSee(Money::format(102_468));
});

it('keeps the guest, the feed and the structured data free of contract prices (CP-05)', function (): void {
    $html = $this->get('/product/lampa')->assertOk()->getContent();
    preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', (string) $html, $json);
    expect(implode('', $json[1]))->not->toContain('512.34');

    Auth::guard('customer')->logout();
    $this->flushSession();
    $this->get('/product/lampa')->assertOk()->assertDontSee('512,34')->assertDontSee('Цена по договору');
    $this->get('/llms.txt')->assertDontSee('512');

    feedSettings();
    $offers = feedOffers(builtFeed());
    expect((string) $offers[$this->product->id]->price)->toBe('1000.00')
        ->and((string) Storage::disk('local')->get(YmlFeedBuilder::PATH))->not->toContain('512.34');
});

it('is not shown to a buyer without a list, and does not open a product closed to the group (CP-06)', function (): void {
    $other = makeCustomer(['customer_group_id' => $this->group->id]);
    signInCustomer($this, $other);
    $this->get('/product/lampa')->assertOk()->assertSee('900')->assertDontSee('Цена по договору');

    $hidden = Category::factory()->create();
    $closed = sellable(['slug' => 'closed', 'category_id' => $hidden->id]);
    PriceListItem::factory()->create(['price_list_id' => $this->list->id, 'product_id' => $closed->id, 'price' => '1.00']);
    $this->group->fill(['category_access_mode' => CategoryAccessMode::AllExcept])->save();
    $this->group->categories()->sync([$hidden->id]);
    CatalogVersion::bump();
    signInCustomer($this, $this->customer);
    Auth::forgetGuards();

    $this->get('/product/closed')->assertNotFound();
    $this->get('/account/contract-prices')->assertOk()->assertSee('Лампа')->assertDontSee($closed->name);
});

it('takes the contract price into a repeated order (CP-05)', function (): void {
    $order = Order::factory()->create(['customer_id' => $this->customer->id]);
    OrderItem::factory()->create(['order_id' => $order->id, 'product_id' => $this->product->id, 'qty' => 3, 'price' => '900.00']);
    app(ViewerContext::class)->actingAs(app(ContractPrices::class)->apply($this->group, $this->customer->refresh()));
    $cart = Cart::factory()->create();
    app(CartService::class)->addFromOrder($cart, $order);
    $line = app(CartService::class)->summary($cart)->lines[0];

    expect($line->currentPrice)->toBe(51_234)->and($line->priceSource)->toBe(PriceSource::Contract)->and($line->priceChanged)->toBeFalse();
});

it('shows the range of a card with variants from the list (CP-06)', function (): void {
    $card = sellable(['slug' => 'futbolka', 'has_variants' => true]);
    $a = ProductVariant::factory()->create(['product_id' => $card->id, 'base_price' => '1000.00']);
    ProductVariant::factory()->create(['product_id' => $card->id, 'base_price' => '1000.00']);
    PriceListItem::factory()->create(['price_list_id' => $this->list->id, 'product_id' => $card->id, 'variant_id' => $a->id, 'price' => '111.11']);

    $this->get('/catalog/'.$card->category->slug)->assertOk()->assertSee('111,11')->assertSee('Цена по договору');
    $this->get('/product/futbolka?variant='.$a->id)->assertOk()->assertSee('111,11')->assertSee('Цена по договору');
});

it('shows the cabinet block with the term only, and the file without the name (CP-09)', function (): void {
    $this->list->forceFill(['name' => 'Договор №5-СЕКРЕТ', 'valid_until' => '2099-12-31'])->save();

    $this->get('/account')->assertOk()->assertSee('Ваши цены по договору')->assertSee('31.12.2099')->assertDontSee('СЕКРЕТ');
    $this->get('/account/contract-prices')->assertOk()->assertSee('512,34')->assertDontSee('СЕКРЕТ');
    $response = $this->get('/account/contract-prices/download')->assertOk();
    $rows = xlsxRows($response->getFile()->getPathname());

    expect($rows[0])->toBe(['Артикул', 'Цена', 'От количества', 'Название'])->and($rows[1][0])->toBe($this->product->sku);
});

it('has no cabinet block for a buyer without a working list (CP-09)', function (): void {
    $this->list->forceFill(['valid_until' => '2000-01-01'])->save();

    $this->get('/account')->assertOk()->assertDontSee('Ваши цены по договору');
    $this->get('/account/contract-prices')->assertNotFound();
});

it('warns the cart when a list ends and shows the ordinary price (CP-07)', function (): void {
    $this->post('/cart/add', ['product_id' => $this->product->id, 'qty' => 1]);
    $this->list->forceFill(['is_active' => false])->save();

    $this->get('/cart')->assertOk()->assertSee('900')->assertDontSee('Цена по договору')->assertSee('Цены изменились');
});

// NF-176: nothing without a list; one query per price load with one.
it('costs no query without a list and one batched query for a viewer with a list (NF-176)', function (): void {
    $others = [sellable(), sellable(), sellable()];
    $count = function (string $url): int {
        Auth::forgetGuards();
        app(ViewerContext::class)->beginRequest();
        $queries = 0;
        $contract = 0;
        DB::listen(function ($query) use (&$contract): void {
            $contract += str_contains($query->sql, 'price_list') ? 1 : 0;
        });
        $this->get($url)->assertOk();

        return $contract;
    };
    $url = '/catalog/'.$this->product->category->slug;

    expect($count->call($this, $url))->toBe(1);
    signInCustomer($this, makeCustomer(['customer_group_id' => $this->group->id]));
    expect($count->call($this, $url))->toBe(0)->and($count->call($this, '/cart'))->toBe(0);

    // Switched off: the assigned list is kept but not read.
    $settings = contractsOn();
    $settings->contract_prices_enabled = false;
    $settings->save();
    signInCustomer($this, $this->customer);
    expect($count->call($this, $url))->toBe(0);
});

it('has no discount struck through for the contract price and respects the «best» mode (CP-03, CP-04)', function (): void {
    contractsOn(ContractPriceMode::Best);
    $this->list->items()->update(['price' => '950.00']);

    $this->get('/product/lampa')->assertOk()->assertDontSee('Цена по договору')->assertSee('900');
});
