<?php

declare(strict_types=1);

use App\Enums\MetrikaPriceMode;
use App\Enums\PriceDisplayMode;
use App\Filament\Pages\Settings\ManageMarketingSettings;
use App\Livewire\Storefront\AddToCart;
use App\Livewire\Storefront\CartPage;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\TelegramAccount;
use App\Models\User;
use App\Services\Analytics\EcommercePayload;
use App\Settings\GeneralSettings;
use App\Settings\MarketingSettings;
use App\Settings\SeoSettings;
use App\Support\TelegramMode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Yandex Metrika (TZ 36.4, AN-01…AN-09, AN-11).
 */
beforeEach(function (): void {
    $this->withoutVite();
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
});

function tgSessionValues(): array
{
    $account = TelegramAccount::factory()->create(['telegram_user_id' => 777]);

    return [TelegramMode::SESSION_KEY => true, TelegramMode::USER_KEY => 777, TelegramMode::ACCOUNT_KEY => $account->id];
}

it('prints no counter while it is off, without a number or outside production (AN-01, AN-02)', function (): void {
    $this->get('/')->assertOk()->assertDontSee('data-metrika', false);

    metrika(['metrika_counter_id' => null]);
    $this->get('/')->assertDontSee('data-metrika', false);

    metrika(['metrika_enabled' => false]);
    $this->get('/')->assertDontSee('data-metrika', false);

    metrika();
    config(['shop.metrika_any_environment' => false]);
    $this->withUnencryptedCookie('cookie_consent', '1')->get('/')->assertDontSee('data-metrika', false)->assertDontSee('mc.yandex.ru', false);

    $this->app->detectEnvironment(fn (): string => 'production');
    $this->get('/')->assertSee('data-metrika', false);
    // TrustHosts works outside tests and keeps its list in a static property.
    Request::setTrustedHosts([]);
});

it('waits for the cookie consent: before it the page holds no address of the service (AN-03)', function (): void {
    metrika();

    $html = $this->get('/')->assertOk()->getContent();

    expect($html)->toContain('data-metrika')->toContain('data-id="12345678"')->toContain('data-pending')
        ->not->toContain('mc.yandex.ru')
        // The banner button tells the script.
        ->toContain("new CustomEvent('shop:consent')");

    $html = $this->withUnencryptedCookie('cookie_consent', '1')->get('/')->getContent();

    expect($html)->toContain('https://mc.yandex.ru/metrika/tag.js')
        ->toContain("ym(12345678, 'init', {\"clickmap\":true,\"trackLinks\":true,\"accurateTrackBounce\":true,\"webvisor\":false,\"ecommerce\":\"dataLayer\"})")
        ->toContain('https://mc.yandex.ru/watch/12345678')
        ->not->toContain('data-pending');
});

it('starts at once without a banner or when the consent is not required (AN-01, AN-03)', function (): void {
    metrika(banner: false);
    $this->get('/')->assertSee('mc.yandex.ru/metrika/tag.js', false);

    metrika(['metrika_require_consent' => false]);
    $this->get('/')->assertSee('mc.yandex.ru/metrika/tag.js', false);
});

it('follows the webvisor and e-commerce settings (AN-01, AN-02)', function (): void {
    metrika(['metrika_webvisor' => true, 'metrika_ecommerce' => false], banner: false);

    $this->get('/')->assertSee('"webvisor":true}', false)->assertDontSee('dataLayer"', false)->assertDontSee('data-ecommerce', false);
});

it('is not printed in a theme or a group preview, on the closed shop page or in the panel (AN-02)', function (): void {
    metrika(banner: false);

    previewAs($this, guestGroup());
    $this->get('/')->assertOk()->assertDontSee('data-metrika', false);

    $this->actingAs(User::factory()->admin()->create());
    $this->get('/'.config('shop.admin_path'))->assertDontSee('data-metrika', false)->assertDontSee('mc.yandex.ru', false);
});

it('is in the Mini App by its setting, with the policy unchanged (AN-09)', function (): void {
    metrika(banner: false);
    connectTelegramBot(['miniapp_enabled' => true]);
    $session = tgSessionValues();

    $without = $this->withSession($session)->get('/')->assertOk();
    $html = $without->getContent();

    expect($html)->toContain('data-tg-topbar')->toContain('mc.yandex.ru/metrika/tag.js')
        // D-104: the official script comes first.
        ->and(strpos($html, 'telegram-web-app.js'))->toBeLessThan(strpos($html, 'mc.yandex.ru'));

    $csp = $without->headers->get('Content-Security-Policy');
    expect($csp)->toContain('frame-ancestors')->not->toContain('script-src')->not->toContain('connect-src')->not->toContain('img-src');

    metrika(['metrika_miniapp' => false], banner: false);
    $off = $this->withSession($session)->get('/')->assertDontSee('data-metrika', false);

    expect($off->headers->get('Content-Security-Policy'))->toBe($csp);
});

it('keeps the security headers of the site (AN-09, NF-77)', function (): void {
    $headers = fn (): array => array_intersect_key(
        $this->get('/')->headers->all(),
        array_flip(['content-security-policy', 'x-frame-options', 'x-content-type-options', 'referrer-policy']),
    );
    $before = $headers();

    metrika(banner: false);

    expect($headers())->toBe($before)->and($before['content-security-policy'][0])->toBe("object-src 'none'; base-uri 'self'");
});

it('puts the product into a detail block with the offer id of the feed (AN-04, AN-05)', function (): void {
    metrika();
    $product = sellable(['name' => 'Кресло </script><b>', 'brand' => 'Acme', 'base_price' => '1234.50']);

    $html = $this->get(route('product.show', $product->slug))->assertOk()->getContent();
    $blocks = ecBlocks($html);

    expect($blocks)->toHaveCount(1)->and($blocks[0]['kind'])->toBe('detail')
        ->and($blocks[0]['data']['currencyCode'])->toBe('RUB')
        ->and($blocks[0]['data']['detail']['products'][0])->toMatchArray([
            'id' => (string) $product->id,
            'name' => 'Кресло </script><b>',
            'brand' => 'Acme',
            'category' => $product->category->name,
            'quantity' => 1,
        ])
        // A number made of the decimal string, not a string.
        ->and($blocks[0]['raw'])->toContain('"price":1234.50')
        // The name cannot close the script.
        ->and($blocks[0]['raw'])->not->toContain('</script>');
});

it('uses the preselected variant and the group price in the detail block (AN-04, AN-05)', function (): void {
    metrika();
    $color = optionWith('Цвет', ['красный', 'синий']);
    $product = variantCard(['base_price' => '100.00'], $color);
    variantOf($product, [$color->values[0]], ['base_price' => '150.00']);
    $second = variantOf($product, [$color->values[1]], ['base_price' => '250.00']);

    $data = ecBlocks($this->get(route('product.show', [$product->slug, 'variant' => $second->id]))->getContent())[0];

    expect($data['data']['detail']['products'][0])->toMatchArray(['id' => $product->id.'v'.$second->id, 'variant' => 'Цвет: синий'])
        ->and($data['raw'])->toContain('"price":250.00')
        ->and(EcommercePayload::offerId(5, 7))->toBe('5v7')
        ->and(EcommercePayload::offerId(5))->toBe('5');
});

it('leaves the price out for a group that sees no prices and for «по запросу» (AN-04)', function (): void {
    metrika();
    $product = sellable(['price_on_request' => true]);

    expect(ecBlocks($this->get(route('product.show', $product->slug))->getContent())[0]['data']['detail']['products'][0])->not->toHaveKey('price');

    configureGuest(['price_display' => PriceDisplayMode::Request]);
    $priced = sellable();

    expect(ecBlocks($this->get(route('product.show', $priced->slug))->getContent())[0]['data']['detail']['products'][0])->not->toHaveKey('price');
});

it('adds no block without the counter or e-commerce (AN-05)', function (): void {
    $product = sellable();
    expect(ecBlocks($this->get(route('product.show', $product->slug))->getContent()))->toBe([]);

    metrika(['metrika_ecommerce' => false]);
    expect(ecBlocks($this->get(route('product.show', $product->slug))->getContent()))->toBe([]);
});

it('sends add with the quantity that got into the cart (AN-06)', function (): void {
    metrika();
    $product = sellable(['base_price' => '300.00', 'stock_qty' => 3, 'brand' => 'Acme']);

    livewireWithCart(AddToCart::class, null, ['productId' => $product->id, 'showQty' => true])
        ->set('qty', 2)->call('add')
        ->assertDispatched('shop-ec', fn (string $name, array $params): bool => $params['payload'] === ['action' => 'add', 'product' => [
            'id' => (string) $product->id, 'name' => $product->name, 'brand' => $product->brand, 'category' => $product->category->name, 'price' => '300.00', 'quantity' => 2,
        ]]);
});

it('flashes the add event of the plain card form to the next page, once (AN-06)', function (): void {
    metrika();
    $product = sellable(['base_price' => '300.00', 'stock_qty' => 10, 'brand' => 'Acme']);
    $expected = ['currencyCode' => 'RUB', 'add' => ['products' => [[
        'id' => (string) $product->id, 'name' => $product->name, 'brand' => 'Acme', 'category' => $product->category->name, 'price' => 300, 'quantity' => 2,
    ]]]];

    $this->from(route('catalog.index'))->post(route('cart.add'), ['product_id' => $product->id, 'qty' => 2])
        ->assertRedirect(route('catalog.index'))->assertSessionHas(EcommercePayload::FLASH_ADD);

    $page = $this->get(route('catalog.index'))->assertOk();
    // «Back» must not render this page again from the HTTP cache and count the add twice: the header cart is a Livewire
    // component, so Livewire sends `no-store` with every page that has a card form.
    expect($page->headers->get('Cache-Control'))->toContain('no-store');
    $blocks = ecBlocks($page->getContent());

    expect($blocks)->toHaveCount(1)
        ->and($blocks[0]['kind'])->toBe('add')
        ->and($blocks[0]['data'])->toEqual($expected)
        ->and($blocks[0]['raw'])->toContain('"price":300.00')
        ->and(ecBlocks($this->get(route('catalog.index'))->getContent()))->toBe([]);
});

it('keeps the flashed add in the page while the consent is pending: no loader, nothing leaves (AN-03, AN-06)', function (): void {
    metrika();
    $product = sellable(['stock_qty' => 10]);

    $this->from(route('catalog.index'))->post(route('cart.add'), ['product_id' => $product->id]);
    $html = $this->get(route('catalog.index'))->assertOk()->getContent();

    expect(ecBlocks($html))->toHaveCount(1)
        ->and($html)->toContain('data-pending')->not->toContain('mc.yandex.ru');
});

it('flashes nothing in the Mini App while the counter is off there (AN-06, AN-09)', function (): void {
    metrika(['metrika_miniapp' => false], banner: false);
    connectTelegramBot(['miniapp_enabled' => true]);
    $product = sellable(['stock_qty' => 10]);

    $this->withSession(tgSessionValues())->from(route('catalog.index'))->post(route('cart.add'), ['product_id' => $product->id])
        ->assertSessionHas('cart_flash')->assertSessionMissing(EcommercePayload::FLASH_ADD);
});

it('prints the flashed add in the Mini App too, on a page the browser does not keep (AN-06, AN-09)', function (): void {
    metrika(banner: false);
    connectTelegramBot(['miniapp_enabled' => true]);
    $product = sellable(['stock_qty' => 10]);

    $this->withSession(tgSessionValues())->from(route('catalog.index'))->post(route('cart.add'), ['product_id' => $product->id]);
    $page = $this->get(route('catalog.index'))->assertOk()->assertSee('data-tg-topbar', false);

    expect(ecBlocks($page->getContent()))->toHaveCount(1)
        ->and($page->headers->get('Cache-Control'))->toContain('no-store');
});

it('answers the card script with the unit that got into the cart (AN-06)', function (): void {
    metrika();
    $product = sellable(['base_price' => '300.00', 'stock_qty' => 10]);

    $this->postJson(route('cart.add'), ['product_id' => $product->id, 'qty' => 2])->assertOk()
        ->assertJsonPath('ecommerce.id', (string) $product->id)
        ->assertJsonPath('ecommerce.price', '300.00')
        ->assertJsonPath('ecommerce.quantity', 2)
        ->assertSessionMissing(EcommercePayload::FLASH_ADD);
});

it('sends nothing from the card form without the counter or e-commerce, or when the add is refused (AN-06)', function (): void {
    $product = sellable(['stock_qty' => 3]);

    $nothing = function () use ($product): void {
        $this->from(route('catalog.index'))->post(route('cart.add'), ['product_id' => $product->id])
            ->assertSessionHas('cart_flash')->assertSessionMissing(EcommercePayload::FLASH_ADD);
        $this->postJson(route('cart.add'), ['product_id' => $product->id])->assertOk()->assertJsonMissingPath('ecommerce');
    };

    $nothing();
    metrika(['metrika_ecommerce' => false]);
    $product->forceFill(['stock_qty' => 10])->save();
    $nothing();

    metrika(['metrika_ecommerce' => true]);
    $this->from(route('catalog.index'))->post(route('cart.add'), ['product_id' => $product->id + 1000])
        ->assertSessionHas('cart_error')->assertSessionMissing(EcommercePayload::FLASH_ADD);
});

it('sends add and remove for the changes made on the cart page only (AN-06)', function (): void {
    metrika();
    $product = sellable(['base_price' => '100.00', 'stock_qty' => 10]);
    $cart = cartWith($product);
    $cart->items()->update(['qty' => 2]);
    $key = $product->id.'_0';

    $component = livewireWithCart(CartPage::class, $cart);
    $component->assertNotDispatched('shop-ec');

    $component->set('qtys.'.$key, 5)->assertDispatched('shop-ec', fn (string $name, array $params): bool => $params['payload']['action'] === 'add' && $params['payload']['product']['quantity'] === 3);
    $component->set('qtys.'.$key, 4)->assertDispatched('shop-ec', fn (string $name, array $params): bool => $params['payload']['action'] === 'remove' && $params['payload']['product']['quantity'] === 1);
    $component->call('remove', $product->id)->assertDispatched('shop-ec', fn (string $name, array $params): bool => $params['payload']['action'] === 'remove' && $params['payload']['product']['quantity'] === 4);
});

it('sends no events while the counter is off (AN-06)', function (): void {
    $product = sellable(['stock_qty' => 3]);

    livewireWithCart(AddToCart::class, null, ['productId' => $product->id])->call('add')->assertNotDispatched('shop-ec')->assertDispatched('cart-updated');
});

it('adds no queries to the home, catalog, product, cart and checkout pages (NF-67, NF-76)', function (): void {
    $product = sellable(['stock_qty' => 5]);
    $cart = cartWith($product);
    $urls = [route('home'), route('catalog.index'), route('product.show', $product->slug), route('cart'), route('checkout')];

    $count = function (string $url) use ($cart): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->withCookie('cart', $cart->token)->withUnencryptedCookie('cookie_consent', '1')->get($url.'?utm_source=yandex')->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    foreach ($urls as $url) {
        $count($url); // warms the caches
        $without = $count($url);
        metrika();
        $count($url);

        expect($count($url))->toBeLessThanOrEqual($without)->toBeLessThanOrEqual(30);
        metrika(['metrika_enabled' => false]);
    }
});

it('shows the warnings and the policy paragraph on its settings tab (AN-01, NF-78)', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    $page = fn () => $this->get(ManageMarketingSettings::getUrl());

    $page()->assertDontSee('вставлен вручную')->assertDontSee('Cookie-баннер выключен')->assertSee('Яндекс Метрика')->assertSee('shop_src');

    $seo = app(SeoSettings::class);
    $seo->head_code = '<script src="https://mc.yandex.ru/metrika/tag.js"></script>';
    $seo->save();
    metrika(banner: false);

    $page()->assertSee('вставлен вручную')->assertSee('Cookie-баннер выключен');
});

it('saves the Metrika and source tabs: blank number to null, digits only (AN-01, AN-15, R16)', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    $page = Livewire\Livewire::test(ManageMarketingSettings::class);
    $page->fillForm(['metrika_enabled' => true, 'metrika_counter_id' => ''])->call('save')->assertHasFormErrors(['metrika_counter_id' => 'required']);
    $page->fillForm(['metrika_counter_id' => '12a4'])->call('save')->assertHasFormErrors(['metrika_counter_id' => 'regex']);
    $page->fillForm(['metrika_counter_id' => '1234567890123'])->call('save')->assertHasFormErrors(['metrika_counter_id']);
    $page->fillForm(['metrika_counter_id' => '87654321', 'metrika_webvisor' => true, 'source_enabled' => false])->call('save')->assertHasNoFormErrors();

    app()->forgetInstance(MarketingSettings::class);
    $settings = app(MarketingSettings::class);
    expect([$settings->metrika_counter_id, $settings->metrika_webvisor, $settings->source_enabled])->toBe(['87654321', true, false]);

    $page->fillForm(['metrika_enabled' => false, 'metrika_counter_id' => ''])->call('save')->assertHasNoFormErrors();
    app()->forgetInstance(MarketingSettings::class);
    expect(app(MarketingSettings::class)->metrika_counter_id)->toBeNull();
});

it('is not printed on the closed shop page (AN-02)', function (): void {
    metrika(banner: false);
    $general = app(GeneralSettings::class);
    $general->shop_open = false;
    $general->save();

    $this->get('/')->assertStatus(503)->assertDontSee('data-metrika', false)->assertDontSee('mc.yandex.ru', false);
});

it('carries the retail price instead of the buyer\'s when the setting says so (AN-04, AN-06)', function (string $mode, string $price): void {
    metrika(['metrika_price_mode' => MetrikaPriceMode::from($mode)]);
    $product = sellable(['base_price' => '300.00', 'stock_qty' => 10]);
    gpTier($product, guestGroup(), 1, '200.00');

    $detail = ecBlocks($this->get(route('product.show', $product->slug))->getContent())[0];
    expect($detail['raw'])->toContain('"price":'.$price);

    livewireWithCart(AddToCart::class, null, ['productId' => $product->id])->call('add')
        ->assertDispatched('shop-ec', fn (string $name, array $params): bool => $params['payload']['product']['price'] === $price);
})->with([
    'the buyer\'s price (the default)' => ['buyer', '200.00'],
    'the retail price' => ['retail', '300.00'],
]);

it('keeps the price of a purchase retail and leaves the revenue out (AN-07)', function (): void {
    $order = Order::factory()->create(['total' => '400.00']);
    OrderItem::factory()->create(['order_id' => $order->id, 'price' => '200.00', 'retail_price' => '300.00', 'qty' => 2, 'total' => '400.00']);
    OrderItem::factory()->create(['order_id' => $order->id, 'price' => '10.00', 'retail_price' => null, 'qty' => 1, 'total' => '10.00']);

    metrika(['metrika_price_mode' => MetrikaPriceMode::Retail]);
    $retail = app(EcommercePayload::class)->purchase($order->load('items'))['purchase'];

    expect($retail['actionField'])->not->toHaveKey('revenue')
        ->and($retail['products'][0]['price'])->toBe('300.00')
        ->and($retail['products'][1])->not->toHaveKey('price');
});
