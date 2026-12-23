<?php

declare(strict_types=1);

require_once __DIR__.'/../Wishlist/Support.php';
require_once __DIR__.'/../Stock/Support.php';
require_once __DIR__.'/../../Support/telegram_miniapp.php';

use App\Enums\AgeRestriction;
use App\Enums\AttributeType;
use App\Enums\CategoryAccessMode;
use App\Enums\FeedAdultMode;
use App\Enums\FeedBuildStatus;
use App\Enums\FeedBuildTrigger;
use App\Enums\ImportMode;
use App\Enums\ImportStatus;
use App\Enums\ProductRelationType;
use App\Enums\SalesMode;
use App\Filament\Pages\Settings\ManageMarketingSettings;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Filament\Resources\PromoLinks\Pages\ViewPromoLink;
use App\Filament\Resources\StockSubscriptions\Pages\ListStockSubscriptions;
use App\Jobs\BuildYmlFeed;
use App\Jobs\ProcessImportChunk;
use App\Jobs\ProcessImportPhotos;
use App\Livewire\Storefront\AddToCart;
use App\Livewire\Storefront\CartRelated;
use App\Livewire\Storefront\CheckoutForm;
use App\Livewire\Storefront\InquiryForm;
use App\Mail\BackInStockMail;
use App\Models\Cart;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\FeedBuild;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductAttributeValue;
use App\Models\PromoCode;
use App\Models\SearchMiss;
use App\Models\SearchSynonym;
use App\Models\StockSubscription;
use App\Models\TelegramAccount;
use App\Models\User;
use App\Models\WishlistItem;
use App\Services\Access\ViewerContext;
use App\Services\Analytics\TrafficSource;
use App\Services\Analytics\TrafficSourceResolver;
use App\Services\Catalog\ProductRelationService;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Export\OrdersExporter;
use App\Services\Feeds\YmlFeedBuilder;
use App\Services\Promo\PromoLinkStats;
use App\Services\Search\SearchSynonymService;
use App\Settings\MarketingSettings;
use chillerlan\QRCode\QRCode;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\SimpleExcel\SimpleExcelReader;
use Tests\Support\ImportFiles;
use Tests\Support\ImportHarness;

/**
 * TZ section 14, scenarios 31–34 (version 3.1). Browser-only and real-service parts (the header counter, localStorage of
 * «recently viewed», Mini App, themes on 1280 and 390 px, the Webmaster check of the feed, a real IndexNow answer, Metrika
 * reports, a QR code read by a phone camera) are the manual checklist of docs/PROGRESS.md.
 */
beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
    resetFormGuard();
});

it('31. put aside, waited, bought: favorites of a guest, «back in stock», registration, import, one letter, deletion', function (): void {
    Mail::fake();
    Storage::fake('local');
    Queue::fake([ProcessImportChunk::class, ProcessImportPhotos::class]);

    $category = Category::factory()->create();
    $mug = sellable(['category_id' => $category->id, 'name' => 'Кружка']);
    $size = optionWith('Размер', ['M', 'L']);
    $shirt = variantCard(['name' => 'Футболка', 'sku' => 'TEE', 'category_id' => $category->id], $size);
    $medium = variantOf($shirt, [$size->values[0]], ['sku' => 'TEE-M', 'stock_qty' => 0]);
    variantOf($shirt, [$size->values[1]], ['sku' => 'TEE-L', 'stock_qty' => 5]);

    // Two hearts: the server answers with the number, the HTML of the page is the same for every visitor.
    $before = (string) $this->get(route('catalog.category', $category->slug))->assertOk()->getContent();
    $first = $this->postJson(route('favorites.toggle'), ['product_id' => $mug->id])->assertOk()->assertJsonPath('count', 1);
    $second = wlWithCookie($this, (string) wlCookieValue($first))->postJson(route('favorites.toggle'), ['product_id' => $shirt->id])
        ->assertOk()->assertJsonPath('count', 2);
    $cookie = (string) wlCookieValue($second);
    $after = (string) wlWithCookie($this, $cookie)->get(route('catalog.category', $category->slug))->getContent();
    preg_match_all('/data-wl-id="\d+"[^>]*aria-pressed="false"/', $before, $plain);
    preg_match_all('/data-wl-id="\d+"[^>]*aria-pressed="false"/', $after, $favorite);
    expect($favorite[0])->toBe($plain[0])->not->toBeEmpty();

    // The missing size: the guest leaves the address with consent, no letter yet.
    bisGuestSubmit($this, $shirt, 'ivan.test@example.com', ['variantId' => $medium->id])
        ->assertSet('sent', true)
        ->assertSee('Сообщим, когда товар появится');
    Mail::assertNotQueued(BackInStockMail::class);
    expect(bisSweep())->toBe(0);

    // Registration from the same browser: the favorites move to the account and the cookie is emptied.
    $this->post(route('customer.register.store'), registrationBody())->assertRedirect();
    $register = wlWithCookie($this, $cookie)->post(route('customer.confirm.store'), ['code' => lastSentCode()])->assertRedirect();
    $customer = Customer::query()->where('email', 'ivan.test@example.com')->firstOrFail();
    expect(WishlistItem::query()->where('customer_id', $customer->id)->pluck('product_id')->sort()->values()->all())->toBe([$mug->id, $shirt->id])
        ->and($register->getCookie('shop_wl', false)?->getExpiresTime())->toBeLessThan(time());

    // Another device: a fresh session of the same account.
    $this->flushSession();
    $this->unencryptedCookies = [];
    nextRequest();
    signInCustomer($this, $customer);
    $this->get(route('favorites'))->assertOk()->assertSee('Кружка')->assertSee('Футболка');

    // The manager imports «Только цены и остатки»; the next run of the command sends one letter.
    $import = ImportHarness::run(ImportHarness::analyzed(ImportFiles::csv([
        ['Артикул', 'Артикул карточки', 'Цена', 'Остаток'],
        ['TEE-M', 'TEE', '1000', '5'],
    ]), ['mode' => ImportMode::PricesStock->value]));
    expect($import->status)->toBe(ImportStatus::Completed)->and($medium->refresh()->stock_qty)->toBe(5);

    app(ViewerContext::class)->beginRequest();
    $this->artisan('shop:notify-back-in-stock')->assertSuccessful();
    $this->artisan('shop:notify-back-in-stock')->assertSuccessful();

    Mail::assertQueued(BackInStockMail::class, 1);
    Mail::assertQueued(BackInStockMail::class, fn (BackInStockMail $mail): bool => $mail->hasTo('ivan.test@example.com')
        && $mail->productName === 'Футболка'
        && str_contains((string) $mail->variantLabel, 'M')
        && str_replace(["\u{202F}", "\u{00A0}"], ' ', (string) $mail->price) === '1 000 ₽'
        && str_contains($mail->url, '?variant='.$medium->id));

    // «Ожидают поступления» shows it as sent.
    $this->actingAs(User::factory()->admin()->create());
    $request = StockSubscription::query()->sole();
    Livewire::test(ListStockSubscriptions::class)->assertTableColumnStateSet('state', 'Отправлено', $request);

    // A product of a hidden category cannot be added by a guest.
    $hidden = Category::factory()->create();
    $secret = sellable(['category_id' => $hidden->id]);
    configureGuest([], CategoryAccessMode::AllExcept, [$hidden]);
    $this->flushSession();
    nextRequest();
    app(ViewerContext::class)->beginRequest();
    $this->postJson(route('favorites.toggle'), ['product_id' => $secret->id])->assertNotFound();

    // The customer deletes the account: nothing of theirs is left.
    app(CustomerAnonymizer::class)->anonymize($customer->refresh());
    expect(WishlistItem::query()->count())->toBe(0)->and(StockSubscription::query()->count())->toBe(0);
});

it('32. found and added more: synonyms, the other layout, missed searches, related products, recently viewed', function (): void {
    $cases = Category::factory()->create(['name' => 'Чехлы']);
    $other = Category::factory()->create(['name' => 'Одежда']);

    // --- Search.
    $this->actingAs(User::factory()->admin()->create());
    app(SearchSynonymService::class)->save(null, ['words' => ['толстовка', 'худи', 'свитшот'], 'is_active' => true]);
    expect(SearchSynonym::query()->count())->toBe(1);
    auth()->logout();

    $hoodie = sellable(['category_id' => $other->id, 'name' => 'Толстовка тёплая', 'sku' => 'HUDI-1']);
    sellable(['category_id' => $other->id, 'name' => 'Кроссовки беговые']);
    $this->get(route('search', ['q' => 'худи']))->assertOk()->assertSee('Толстовка тёплая');
    $exact = sellable(['category_id' => $other->id, 'name' => 'Набор худи', 'sku' => 'HUDI']);
    $html = (string) $this->get(route('search', ['q' => 'HUDI']))->assertOk()->getContent();
    expect(strpos($html, 'Набор худи'))->toBeLessThan(strpos($html, 'Толстовка тёплая'));

    $this->get(route('search', ['q' => 'rhjccjdrb']))->assertOk()->assertSee('Кроссовки беговые')->assertSeeText('Показаны результаты по запросу «кроссовки».');
    $this->get(route('search', ['q' => 'rhjccjdrb', 'exact' => 1]))->assertOk()->assertSeeText('ничего не найдено');

    $this->get(route('search', ['q' => 'гироскутер']))->assertOk();
    $this->get(route('search', ['q' => 'гироскутер']))->assertOk();
    $this->get(route('search', ['q' => '+7 999 123-45-67']))->assertOk();
    expect(SearchMiss::query()->pluck('hits', 'query')->all())->toBe(['гироскутер' => 1]);

    // --- Related products.
    $case = sellable(['category_id' => $cases->id, 'name' => 'Чехол синий']);
    $twin = sellable(['category_id' => $cases->id, 'name' => 'Чехол голубой']);
    sellable(['category_id' => $cases->id, 'name' => 'Чехол без признаков']);
    $glass = sellable(['category_id' => $cases->id, 'name' => 'Защитное стекло']);
    $material = attrService()->createAttribute(['name' => 'Материал', 'type' => AttributeType::List, 'is_filterable' => true]);

    foreach ([$case, $twin] as $item) {
        attrService()->setProductValues($item, [['attribute_id' => $material->id, 'values' => 'Силикон']], false, false);
    }

    expect(ProductAttributeValue::query()->count())->toBe(2);
    $this->actingAs(User::factory()->admin()->create());
    app(ProductRelationService::class)->sync($case, ProductRelationType::BoughtTogether, [$glass->id], bothWays: true);

    // A wholesale product hidden from guests, set as «С этим покупают».
    $wholesale = CustomerGroup::factory()->create(['code' => 'opt2', 'name' => 'Опт']);
    $hiddenCategory = Category::factory()->create();
    $secret = sellable(['category_id' => $hiddenCategory->id, 'name' => 'Оптовый кабель', 'base_price' => '1000.00']);
    gpTier($secret, $wholesale, 1, '600.00');
    configureGuest([], CategoryAccessMode::AllExcept, [$hiddenCategory]);
    app(ProductRelationService::class)->sync($case, ProductRelationType::BoughtTogether, [$glass->id, $secret->id]);
    auth()->logout();
    app(ViewerContext::class)->beginRequest();

    $page = (string) $this->get(route('product.show', $case->slug))->assertOk()->getContent();
    preg_match('#data-related="bought-together".*?</section>#s', $page, $bought);
    preg_match('#data-related="similar".*?</section>#s', $page, $similar);
    expect($bought[0])->toContain('Защитное стекло')->not->toContain('Оптовый кабель')
        ->and($page)->not->toContain('Оптовый кабель')
        ->and(strpos($similar[0], 'Чехол голубой'))->not->toBeFalse()
        ->and(strpos($similar[0], 'Чехол голубой'))->toBeLessThan(strpos($similar[0], 'Чехол без признаков'));
    $this->get(route('product.show', $glass->slug))->assertSee('data-related="bought-together"', false)->assertSee('Чехол синий');

    // The cart with the case offers the glass, not what is in the cart already.
    Livewire::test(CartRelated::class, ['productIds' => [$case->id]])->assertSee('Защитное стекло')->assertDontSee('Оптовый кабель');
    Livewire::test(CartRelated::class, ['productIds' => [$case->id, $glass->id]])->assertDontSee('data-related="cart-bought-together"', false);

    // --- Recently viewed: the fragment of the ids kept by the browser; nothing about views is stored.
    $ids = implode(',', [$case->id, $twin->id, $glass->id, $hoodie->id, $secret->id]);
    $fragment = (string) $this->get(route('products.cards', ['ids' => $ids]))->assertOk()->getContent();
    expect($fragment)->toContain('Чехол синий')->toContain('Толстовка тёплая')->not->toContain('Оптовый кабель')
        ->and(Schema::hasTable('product_views'))->toBeFalse();

    // The wholesaler sees the hidden product with their own price.
    $customer = Customer::factory()->create(['customer_group_id' => $wholesale->id]);
    signInCustomer($this, $customer);
    app(ViewerContext::class)->beginRequest();
    $mine = str_replace(["\u{202F}", "\u{00A0}"], ' ', (string) $this->get(route('products.cards', ['ids' => $ids]))->getContent());
    expect($mine)->toContain('Оптовый кабель')->toContain('600 ₽');
    $this->get(route('product.show', $case->slug))->assertSee('Оптовый кабель');

    // NF-67: the product page stays within 30 queries.
    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->get(route('product.show', $case->slug))->assertOk();
    expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(30);
    DB::disableQueryLog();
});

/** A fresh visitor of the storefront: no session, no cookies. */
function v31NewVisitor(): void
{
    $test = test()->target;
    (function (): void {
        $this->flushSession();
        $this->unencryptedCookies = [];
        $this->defaultCookies = [];
    })->call($test);
    nextRequest();
}

/** @return array<string, mixed> */
function v31LdProduct(string $html): array
{
    preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);

    return collect($m[1])->map(fn (string $json): array => json_decode($json, true, 512, JSON_THROW_ON_ERROR))->firstWhere('@type', 'Product');
}

/** Places the cart through the checkout form and returns the newest request. */
function v31Checkout(Cart $cart): Order
{
    resetFormGuard();
    $component = livewireWithCart(CheckoutForm::class, $cart);
    test()->travel(5)->seconds();
    fillCheckout($component, 'samovyvoz', ['name' => 'Покупатель Секретный', 'phone' => '8 900 765-43-21', 'email' => 'secret@example.com'])
        ->call('submit')->assertHasNoErrors();

    return Order::query()->latest('id')->firstOrFail();
}

it('33. the catalog goes to search: the YML feed, IndexNow, llms.txt and JSON-LD', function (): void {
    Storage::fake('local');
    config(['app.url' => 'https://shop.test']);
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response('', 202)]);
    generalSettings(['shop_name' => 'Лавка']);
    $admin = User::factory()->admin()->create();

    // --- A catalog with a hidden wholesale category, a T-shirt with one empty size, an 18+ and a photo-less product.
    $clothes = Category::factory()->create(['name' => 'Одежда', 'slug' => 'clothes']);
    $wholesale = Category::factory()->create(['name' => 'Опт', 'slug' => 'opt-only']);
    $size = optionWith('Размер', ['S', 'M', 'L']);
    $shirt = variantCard(['name' => 'Футболка', 'slug' => 'tee', 'category_id' => $clothes->id], $size);
    $small = variantOf($shirt, [$size->values[0]], ['sku' => 'TEE-S', 'stock_qty' => 5]);
    $medium = variantOf($shirt, [$size->values[1]], ['sku' => 'TEE-M', 'stock_qty' => 3]);
    variantOf($shirt, [$size->values[2]], ['sku' => 'TEE-L', 'stock_qty' => 0]);
    $lamp = feedProduct('Лампа', ['slug' => 'lamp'], $clothes);
    $adult = feedProduct('Нож складной', ['age_restriction' => AgeRestriction::Age18], $clothes);
    feedProduct('Без фото', [], $clothes);
    $secret = feedProduct('Кабель в бухте', ['slug' => 'cable'], $wholesale);

    foreach ([$shirt, $lamp, $adult, $secret] as $product) {
        feedPhoto($product);
    }

    gpTier($small, CustomerGroup::query()->where('code', 'opt')->firstOrFail(), 1, '778.90');
    configureGuest([], CategoryAccessMode::AllExcept, [$wholesale]);
    $this->travelTo(now()->startOfSecond());

    // --- The administrator switches the feed on with the defaults and presses «Собрать сейчас».
    $this->actingAs($admin);
    Livewire::test(ManageMarketingSettings::class)->fillForm(['feed_enabled' => true])->call('save')->assertHasNoFormErrors();
    Livewire::test(ManageMarketingSettings::class)->callFormComponentAction('feedActions', 'buildFeed');

    $served = fn (): string => $this->get('/feeds/yml.xml')->assertOk()->baseResponse->getFile()->getContent();
    $body = $served();
    $xml = new SimpleXMLElement($body);
    $offers = feedOffers($xml);

    expect(array_map(strval(...), array_keys($offers)))->toEqualCanonicalizing([$shirt->id.'v'.$small->id, $shirt->id.'v'.$medium->id, (string) $lamp->id])
        ->and($body)->not->toContain('Опт')->not->toContain('778.90')->not->toContain('Кабель')->not->toContain('Нож')->not->toContain('Без фото');

    foreach ([$small, $medium] as $variant) {
        $offer = $offers[$shirt->id.'v'.$variant->id];
        expect((string) $offer['group_id'])->toBe((string) $shirt->id)
            ->and((string) $offer->url)->toContain('?variant='.$variant->id)
            ->and((string) $offer->price)->toBe('1000.00')
            ->and((string) $offer->xpath('param[@name="Размер"]')[0])->toBe($variant->is($small) ? 'S' : 'M');
    }

    $build = FeedBuild::query()->latest('id')->firstOrFail();
    expect($build->status)->toBe(FeedBuildStatus::Completed)
        ->and($build->offers_count)->toBe(3)
        ->and($build->skipped)->toMatchArray(['adult' => 1, 'no_photo' => 1, 'unavailable' => 1]);
    Livewire::test(ManageMarketingSettings::class)
        ->assertSee(__('feed.state.offers', ['count' => 3]))
        ->assertSee(__('feed.skipped.adult'))->assertSee(__('feed.skipped.no_photo'));

    // 18+ «выгружать с пометкой»: saving queues the rebuild.
    Livewire::test(ManageMarketingSettings::class)->fillForm(['feed_adult_mode' => FeedAdultMode::Mark->value])->call('save')->assertHasNoFormErrors();
    $marked = feedOffers(publishedFeed());
    expect($marked)->toHaveKey((string) $adult->id)
        ->and((string) $marked[(string) $adult->id]->adult)->toBe('true');

    // --- A build split into several jobs gives the same file; a failing second job keeps the old one.
    $whole = (string) Storage::disk('local')->get(YmlFeedBuilder::PATH);
    $builder = app(YmlFeedBuilder::class)->withChunk(1);
    $run = $builder->start(FeedBuildTrigger::Manual)->run;
    $cursor = 0;
    $steps = 0;

    while ($cursor !== null) {
        $cursor = $builder->step($run, $cursor, microtime(true) - 1);
        $steps++;
    }

    $builder->finish($run);
    expect($steps)->toBeGreaterThan(2)->and((string) Storage::disk('local')->get(YmlFeedBuilder::PATH))->toBe($whole);

    Queue::fake();
    $run = $builder->start(FeedBuildTrigger::Manual)->run;
    $cursor = $builder->step($run, 0, microtime(true) - 1);
    Storage::disk('local')->delete('feeds/tmp/'.$run.'.part');
    Storage::disk('local')->makeDirectory('feeds/tmp/'.$run.'.part');
    app()->call([new BuildYmlFeed($run, $cursor), 'handle']);
    expect(FeedBuild::query()->where('run', $run)->firstOrFail()->status)->toBe(FeedBuildStatus::Failed)
        ->and((string) Storage::disk('local')->get(YmlFeedBuilder::PATH))->toBe($whole);

    // --- IndexNow: the key file, then one request with the changed public addresses.
    Livewire::test(ManageMarketingSettings::class)->fillForm(['indexnow_enabled' => true])->call('save')->assertHasNoFormErrors();
    app()->forgetInstance(MarketingSettings::class);
    $key = (string) app(MarketingSettings::class)->indexnow_key;
    $this->get('/'.$key.'.txt')->assertOk()->assertSee($key, false);
    $this->get('/'.str_repeat('a', 32).'.txt')->assertNotFound();

    nextRequest();
    $shirt->update(['description' => '<p>Новое описание</p>']);
    $secret->update(['name' => 'Кабель новый']);
    $lamp->update(['is_active' => false]);

    app()->detectEnvironment(fn (): string => 'production');
    $this->artisan('shop:indexnow')->assertSuccessful();
    $this->artisan('shop:indexnow')->assertSuccessful();
    app()->detectEnvironment(fn (): string => 'testing');

    Http::assertSentCount(1);
    Http::assertSent(function (ClientRequest $request): bool {
        $urls = $request['urlList'];
        sort($urls);

        return $urls === ['https://shop.test/product/lamp', 'https://shop.test/product/tee'];
    });

    // --- llms.txt and the JSON-LD of the T-shirt.
    auth()->logout();
    v31NewVisitor();
    $llms = (string) $this->get('/llms.txt')->assertOk()->getContent();
    expect($llms)->toContain('# Лавка')->toContain('https://shop.test/catalog/clothes')->toContain('https://shop.test/feeds/yml.xml')
        ->not->toContain('Опт')->not->toContain('opt-only');

    $ld = v31LdProduct((string) $this->get(route('product.show', 'tee'))->assertOk()->getContent())['offers'];
    expect($ld['offers'])->toHaveCount(3)
        ->and(array_column($ld['offers'], 'availability'))->toBe([
            'https://schema.org/InStock', 'https://schema.org/InStock', 'https://schema.org/OutOfStock',
        ]);
});

it('34. the source of an order is visible: consent, Metrika e-commerce, traffic source, export and QR codes', function (): void {
    $this->withoutVite();
    Storage::fake('local');
    config(['app.url' => 'https://shop.test', 'shop.metrika_any_environment' => true]);
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0, 'reservation_hours' => 48, 'reservation_via_cart' => true]);
    legalSettings(['cookie_banner_enabled' => true, 'cookie_banner_text' => 'Мы используем cookie']);
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    Livewire::test(ManageMarketingSettings::class)
        ->fillForm(['metrika_enabled' => true, 'metrika_counter_id' => '12345678'])->call('save')->assertHasNoFormErrors();
    auth()->logout();

    $color = optionWith('Цвет', ['красный', 'синий']);
    $shirt = variantCard(['name' => 'Футболка', 'slug' => 'tee'], $color);
    variantOf($shirt, [$color->values[0]], ['stock_qty' => 5]);
    $blue = variantOf($shirt, [$color->values[1]], ['stock_qty' => 5]);
    $table = sellable(['name' => 'Стол', 'slug' => 'table', 'base_price' => '500.00', 'stock_qty' => 20, 'sales_mode' => SalesMode::Cart]);
    $shelf = sellable(['name' => 'Полка', 'base_price' => '200.00', 'stock_qty' => 20, 'sales_mode' => SalesMode::Reservation]);
    $question = sellable(['sales_mode' => SalesMode::Inquiry]);
    PromoCode::factory()->create(['code' => 'SPRING10']);

    // --- The labelled first visit: no counter and no source cookie before the consent, the cookie after it.
    v31NewVisitor();
    $html = (string) $this->get('/product/table?utm_source=yandex&utm_medium=cpc&utm_campaign=spring')
        ->assertOk()->assertCookieMissing(TrafficSourceResolver::COOKIE)->getContent();
    expect($html)->toContain('data-pending')->not->toContain('mc.yandex.ru')->toContain("new CustomEvent('shop:consent')");

    $accepted = $this->withUnencryptedCookie('cookie_consent', '1')->get('/product/table')->assertOk();
    $source = $accepted->getCookie(TrafficSourceResolver::COOKIE);
    expect($source)->not->toBeNull()->and((string) $accepted->getContent())->toContain('mc.yandex.ru/metrika/tag.js')->not->toContain('data-pending');

    // --- detail carries the offer id of the feed, add carries the quantity.
    feedSettings();
    $offers = feedOffers(builtFeed());
    $detail = ecBlocks((string) $this->get(route('product.show', [$shirt->slug, 'variant' => $blue->id]))->getContent())[0];
    $id = $detail['data']['detail']['products'][0]['id'];
    expect($detail['kind'])->toBe('detail')->and($id)->toBe($shirt->id.'v'.$blue->id)->and($offers)->toHaveKey($id);

    livewireWithCart(AddToCart::class, null, ['productId' => $table->id, 'showQty' => true])
        ->set('qty', 2)->call('add')
        ->assertDispatched('shop-ec', fn (string $name, array $params): bool => $params['payload']['action'] === 'add'
            && $params['payload']['product']['id'] === (string) $table->id && $params['payload']['product']['quantity'] === 2);

    // --- The next day, another label: the first visit wins. One purchase, without personal data, once.
    $this->travel(1)->days();
    v31NewVisitor();
    Livewire::withCookie(TrafficSourceResolver::COOKIE, $source->getValue());
    $this->withUnencryptedCookie('cookie_consent', '1')->withCookie(TrafficSourceResolver::COOKIE, $source->getValue())
        ->get('/?utm_source=vk')->assertOk();
    $cart = cartWith($table);
    $cart->forceFill(['promo_code' => 'SPRING10'])->save();
    $order = v31Checkout($cart);

    $blocks = ecBlocks((string) $this->get(route('order.thanks', $order->uuid))->assertOk()->getContent());
    expect($blocks)->toHaveCount(1)
        ->and($blocks[0]['kind'])->toBe('purchase')
        ->and($blocks[0]['data']['purchase']['actionField'])->toMatchArray(['id' => $order->number, 'coupon' => 'SPRING10'])
        ->and($blocks[0]['raw'])->toContain('"revenue":450.00')
        ->and($blocks[0]['data']['purchase']['products'][0])->toMatchArray(['id' => (string) $table->id, 'quantity' => 1])
        ->and($blocks[0]['raw'])->not->toContain('Секретный')->not->toContain('secret@')->not->toContain('765')->not->toContain($order->uuid);
    expect(ecBlocks((string) $this->get(route('order.thanks', $order->uuid))->getContent()))->toBe([]);

    expect([$order->utm_source, $order->utm_medium, $order->utm_campaign, $order->landing_path])->toBe(['yandex', 'cpc', 'spring', '/product/table'])
        ->and($order->source_seen_at)->not->toBeNull()
        ->and($order->source_seen_at->isYesterday())->toBeTrue();

    // --- A mixed cart: two purchases with one source; an inquiry is a goal only.
    $mixed = v31Checkout(cartWith($table, $shelf));
    $pair = Order::query()->whereKey([$mixed->id, $mixed->related_order_id])->orderBy('id')->get();
    $blocks = ecBlocks((string) $this->get(route('order.thanks', $pair[0]->uuid))->getContent());
    expect($pair)->toHaveCount(2)
        ->and($pair->pluck('utm_source')->all())->toBe(['yandex', 'yandex'])
        ->and(array_column($blocks, 'goal'))->toBe(['shop_order', 'shop_reservation'])
        ->and($blocks[0]['data']['purchase']['actionField']['id'])->not->toBe($blocks[1]['data']['purchase']['actionField']['id']);

    resetFormGuard();
    $form = Livewire::test(InquiryForm::class, ['productId' => $question->id]);
    $this->travel(5)->seconds();
    $form->set('name', 'Покупатель')->set('phone', '8 900 765-43-21')->set('consent', true)->call('submit')->assertHasNoErrors();
    $inquiry = Order::query()->latest('id')->firstOrFail();
    $blocks = ecBlocks((string) $this->get(route('order.thanks', $inquiry->uuid))->getContent());
    expect($blocks)->toHaveCount(1)->and([$blocks[0]['kind'], $blocks[0]['goal'], $blocks[0]['data']])->toBe(['goal', 'shop_inquiry', null]);

    // --- The panel: the card, the filter and the export.
    v31NewVisitor();
    $this->actingAs($admin);
    Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
        ->assertSee(['yandex', 'cpc', 'spring', '/product/table', __('analytics.source.fields.landing_path'), __('analytics.source.fields.source_seen_at')]);
    Livewire::test(ListOrders::class)->filterTable('source', 'yandex')->assertCanSeeTableRecords([$order])
        ->resetTableFilters()->filterTable('source', 'vk')->assertCanNotSeeTableRecords([$order]);

    $path = tempnam(sys_get_temp_dir(), 'v31').'.xlsx';
    app(OrdersExporter::class)->export(['source' => 'yandex'], $path);
    $rows = SimpleExcelReader::create($path)->noHeaderRow()->getRows()->values()->all();
    unlink($path);
    expect(array_slice($rows[0], -3))->toBe(['Источник', 'Канал трафика', 'Кампания'])
        ->and(array_slice($rows[1], -3))->toBe(['yandex', 'cpc', 'spring']);

    // --- The Mini App has the counter, with the same Content-Security-Policy as without it.
    auth()->logout();
    connectTelegramBot(['miniapp_enabled' => true]);
    $session = tgSession(TelegramAccount::factory()->create(['telegram_user_id' => 777]));
    v31NewVisitor();
    $on = $this->withSession($session)->withUnencryptedCookie('cookie_consent', '1')->get('/')->assertOk();
    expect((string) $on->getContent())->toContain('mc.yandex.ru/metrika/tag.js');
    setSettings(MarketingSettings::class, ['metrika_enabled' => false]);
    $off = $this->withSession($session)->get('/')->assertOk()->assertDontSee('mc.yandex.ru', false);
    expect($on->headers->get('Content-Security-Policy'))->toBe($off->headers->get('Content-Security-Policy'))->not->toBeNull();

    // --- The promo link /go/flyer and its QR code.
    $link = promoLink(['slug' => 'flyer', 'target_type' => 'product', 'target_id' => $table->id, 'target_url' => null, 'utm_source' => 'flyer', 'utm_medium' => null, 'utm_campaign' => null]);
    v31NewVisitor();
    $this->actingAs($admin);
    $png = route('admin.promo-links.qr', ['promoLink' => $link->id, 'format' => 'png']);
    $svg = route('admin.promo-links.qr', ['promoLink' => $link->id, 'format' => 'svg']);
    Livewire::test(ViewPromoLink::class, ['record' => $link->id])->mountAction(TestAction::make('qr'))
        ->assertMountedActionModalSee(['https://shop.test/go/flyer', 'Скачать PNG', 'Скачать SVG']);
    $image = (string) $this->get($png)->assertOk()->assertHeader('Content-Type', 'image/png')->getContent();
    expect((string) (new QRCode)->readFromBlob($image)->data)->toBe('https://shop.test/go/flyer');
    $this->get($svg)->assertOk()->assertHeader('Content-Type', 'image/svg+xml');

    $this->actingAs(staffWith(['dashboard.view']));
    $this->get($png)->assertForbidden();
    auth()->logout();

    // A new guest follows the code and orders: the source «flyer», the link and the click.
    v31NewVisitor();
    Livewire::withCookie(TrafficSourceResolver::COOKIE, '');
    $visit = $this->get('/go/flyer', ['User-Agent' => 'Mozilla/5.0 (iPhone)'])->assertRedirect();
    // PM-24: the binding comes from the cookie the click has set, not from the test.
    $linkCookie = $visit->getCookie('shop_pl')?->getValue();
    expect($linkCookie)->toBe((string) $link->id);
    $target = (string) $visit->headers->get('Location');
    $this->withCookie('shop_pl', (string) $linkCookie)->get($target)->assertOk();
    expect(TrafficSource::from(session(TrafficSourceResolver::SESSION_KEY))->toArray()['utm_source'])->toBe('flyer');
    Livewire::withCookie('shop_pl', (string) $linkCookie);
    $order = v31Checkout(cartWith($table));

    expect([$order->utm_source, $order->promo_link_id])->toBe(['flyer', $link->id])
        ->and(app(PromoLinkStats::class)->summary($link)['clicks'])->toBe(1)
        ->and(app(PromoLinkStats::class)->summary($link)['orders'])->toBe(1);
});
