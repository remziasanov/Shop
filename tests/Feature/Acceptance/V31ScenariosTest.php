<?php

declare(strict_types=1);

require_once __DIR__.'/../Wishlist/Support.php';
require_once __DIR__.'/../Stock/Support.php';

use App\Enums\AttributeType;
use App\Enums\CategoryAccessMode;
use App\Enums\ImportMode;
use App\Enums\ImportStatus;
use App\Enums\ProductRelationType;
use App\Filament\Resources\StockSubscriptions\Pages\ListStockSubscriptions;
use App\Jobs\ProcessImportChunk;
use App\Jobs\ProcessImportPhotos;
use App\Livewire\Storefront\CartRelated;
use App\Mail\BackInStockMail;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Product;
use App\Models\ProductAttributeValue;
use App\Models\SearchMiss;
use App\Models\SearchSynonym;
use App\Models\StockSubscription;
use App\Models\User;
use App\Models\WishlistItem;
use App\Services\Access\ViewerContext;
use App\Services\Catalog\ProductRelationService;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Search\SearchSynonymService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\ImportFiles;
use Tests\Support\ImportHarness;

/**
 * TZ section 14, scenarios 31 and 32 (version 3.1). Browser-only parts (the header counter, localStorage of «recently
 * viewed», Mini App, themes on 1280 and 390 px) are the manual checklist of docs/PROGRESS.md.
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
