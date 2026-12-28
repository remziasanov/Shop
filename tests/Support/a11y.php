<?php

declare(strict_types=1);

use App\Enums\CookieBannerMode;
use App\Enums\SalesMode;
use App\Livewire\Storefront\CheckoutDestinationForm;
use App\Models\BlogRubric;
use App\Models\Cart;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Page;
use App\Models\Product;
use App\Models\ProductImage;
use App\Services\Cart\CartService;
use App\Settings\CatalogSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

require_once __DIR__.'/home.php';
require_once __DIR__.'/customers.php';
require_once __DIR__.'/sales.php';
require_once __DIR__.'/variants.php';
require_once __DIR__.'/variant_storefront.php';
require_once __DIR__.'/bundles.php';
require_once __DIR__.'/blog.php';
require_once __DIR__.'/collections.php';
require_once __DIR__.'/reviews.php';
require_once __DIR__.'/seo.php';
require_once __DIR__.'/age.php';
require_once __DIR__.'/certificates.php';
require_once __DIR__.'/loyalty.php';
require_once __DIR__.'/delivery.php';
require_once __DIR__.'/storefront_sales.php';

/**
 * A small shop with every storefront area filled, deterministic (fixed time, fixed faker seed, explicit texts), for
 * the accessibility linters and the «nothing visible changed» baseline of stage 35 (AX-02, NF-163).
 *
 * @return array{category: Category, plain: Product, shirt: Product, bundle: Product, cart: Cart, customer: Customer, orderUuid: string, blogSlug: string, collectionSlug: string, pageSlug: string}
 */
function a11yShop(): array
{
    Cache::flush();
    fake()->seed(35);
    Carbon::setTestNow('2026-12-24 12:00:00');

    sales(['min_order_amount' => 0, 'reservation_via_cart' => false]);

    $category = Category::factory()->create(['name' => 'Одежда', 'slug' => 'odezhda', 'description' => '<p>Тёплая одежда и <a href="/page/dostavka">доставка</a></p>', 'sort_order' => 1]);
    Category::factory()->childOf($category)->create(['name' => 'Футболки', 'slug' => 'futbolki']);

    $plain = Product::factory()->inCategory($category)->create([
        'name' => 'Кружка', 'slug' => 'kruzhka', 'sku' => 'MUG-1', 'brand' => 'Марка', 'short_description' => 'Керамика',
        'description' => '<p>Крепкая кружка, <a href="/page/dostavka">как заказать</a>.</p>', 'base_price' => '500.00',
        'compare_at_price' => '700.00', 'stock_qty' => 5, 'sales_mode' => SalesMode::Both, 'is_new' => true, 'is_featured' => true,
        'created_at' => '2026-01-01 00:00:00',
    ]);
    foreach (range(1, 3) as $i) {
        ProductImage::factory()->create([
            'product_id' => $plain->id, 'sort_order' => $i,
            'path_large' => "products/1/p{$i}-1600.webp", 'path_medium' => "products/1/p{$i}-800.webp", 'path_small' => "products/1/p{$i}-400.webp",
        ]);
    }
    $pled = Product::factory()->inCategory($category)->create([
        'name' => 'Плед', 'slug' => 'pled', 'sku' => 'PLED-1', 'brand' => 'Север', 'short_description' => 'Плед', 'description' => 'Текст',
        'base_price' => '2000.00', 'stock_qty' => 0, 'sales_mode' => SalesMode::Both, 'created_at' => '2026-01-02 00:00:00',
    ]);

    $shirt = vsShirt(['name' => 'Футболка', 'slug' => 'futbolka', 'brand' => 'Марка', 'short_description' => 'Хлопок', 'description' => 'Мягкая', 'created_at' => '2026-01-03 00:00:00'])['card'];
    $shirt->forceFill(['category_id' => $category->id])->save();

    $choice = choiceSet();
    $bundle = $choice['bundle'];

    publishedReview($plain, 5, ['author_name' => 'Анна', 'body' => 'Хорошая кружка', 'created_at' => '2026-02-01 00:00:00', 'published_at' => '2026-02-01 00:00:00']);
    reviewsOn();

    enableBlog();
    $rubric = BlogRubric::factory()->create(['name' => 'Советы', 'slug' => 'sovety']);
    $post = article(['title' => 'Как выбрать размер', 'slug' => 'kak-vybrat-razmer', 'rubric_id' => $rubric->id, 'excerpt' => 'Коротко о размерах', 'content' => '<p>Читайте про <a href="/page/dostavka">доставку</a>.</p>', 'published_at' => '2026-03-01 00:00:00']);

    colEnable();
    $collection = colManual([$plain->id, $shirt->id], ['name' => 'Подарки', 'slug' => 'podarki']);

    $page = Page::factory()->create(['title' => 'Доставка', 'slug' => 'dostavka', 'content' => '<p>Условия на <a href="https://example.com" target="_blank" rel="noopener">сайте перевозчика</a>.</p>', 'is_active' => true]);

    $slide = [
        'title' => 'Распродажа', 'subtitle' => 'До конца недели', 'image_alt' => 'Витрина', 'button_text' => 'Подробнее', 'button_link' => '/catalog',
        'image' => bannerImage('a'),
    ];
    storeHomeBlocks([
        homeBlock('slider', ['autoplay' => true, 'interval' => 5, 'slides' => [$slide, ['title' => 'Второй слайд', 'button_text' => 'Подробнее', 'button_link' => '/catalog/odezhda', 'image' => bannerImage('b')]]]),
        homeBlock('categories', ['title' => 'Разделы', 'mode' => 'auto', 'max_count' => 8]),
        homeBlock('products', ['title' => 'Хиты', 'source' => 'manual', 'product_ids' => [$plain->id, $shirt->id], 'limit' => 4, 'sort' => 'default', 'show_all' => true]),
        homeBlock('advantages', ['items' => [['icon' => 'star', 'title' => 'Качество', 'text' => 'Проверено']]]),
        homeBlock('text', ['title' => 'О нас', 'content' => '<p>Мы <a href="/page/dostavka">доставляем</a></p>']),
        homeBlock('faq', ['title' => 'Вопросы', 'items' => [['question' => 'Как оплатить?', 'answer' => 'Наличными при получении']]]),
        homeBlock('posts', ['title' => 'Статьи', 'count' => 3]),
        homeBlock('collections', ['title' => 'Подборки']),
    ]);

    $customer = makeCustomer(['name' => 'Иван Тестов', 'email' => 'ivan@example.com', 'phone' => '+79001234567']);
    CustomerAddress::factory()->default()->create(['customer_id' => $customer->id, 'label' => 'Дом', 'recipient_name' => 'Иван', 'phone' => '+79001234567', 'address' => 'г. Тестоград, ул. Примерная, д. 1']);
    $order = boughtOrder($plain, $customer, ['created_at' => '2026-04-01 00:00:00', 'number' => 'Z-00001']);

    $cart = Cart::factory()->create();
    app(CartService::class)->add($cart, $plain->refresh(), 1);

    $own = Cart::factory()->create(['customer_id' => $customer->id]);
    app(CartService::class)->add($own, $plain->refresh(), 2);

    // The helpers above (the set, the variant cards) make their own categories and texts with Faker, and its sequence
    // is not the same everywhere (it differed on PHP 8.4 and 8.5 and in a long MySQL run): what the pages show of
    // them is named here.
    Category::query()->whereNotIn('id', [$category->id])->whereNot('slug', 'futbolki')->orderBy('id')->get()
        ->each(fn (Category $other, int $i) => $other->forceFill(['name' => 'Раздел '.($i + 1), 'slug' => 'razdel-'.($i + 1), 'description' => '<p>Раздел</p>'])->save());
    Product::query()->whereNotIn('id', [$plain->id, $pled->id, $shirt->id])->orderBy('id')->get()
        ->each(fn (Product $other) => $other->forceFill(['brand' => 'Марка', 'short_description' => $other->name, 'description' => '<p>'.$other->name.'</p>'])->save());

    Cache::flush();

    return [
        'category' => $category, 'plain' => $plain, 'shirt' => $shirt, 'bundle' => $bundle, 'cart' => $cart->refresh(),
        'customer' => $customer, 'orderUuid' => $order->uuid, 'blogSlug' => $post->slug, 'collectionSlug' => $collection->slug, 'pageSlug' => $page->slug,
    ];
}

/**
 * The storefront pages the accessibility tests open: name => [address, needs a signed-in customer].
 *
 * @param  array<string, mixed>  $shop
 * @return array<string, array{0: string, 1: bool}>
 */
function a11yPages(array $shop): array
{
    $guest = [
        'home' => '/',
        'catalog' => '/catalog',
        'category' => '/catalog/odezhda',
        'category-filtered' => '/catalog/odezhda?brand[]='.rawurlencode('Марка').'&price_from=100',
        'product' => '/product/kruzhka',
        'product-variants' => '/product/futbolka',
        'product-bundle' => '/product/'.$shop['bundle']->slug,
        'cart' => '/cart',
        'checkout' => '/checkout',
        'search' => '/search?q='.rawurlencode('кружка'),
        'search-empty' => '/search?q=zzzz',
        'blog' => '/blog',
        'blog-post' => '/blog/'.$shop['blogSlug'],
        'collections' => '/collections',
        'collection' => '/collections/'.$shop['collectionSlug'],
        'page' => '/page/'.$shop['pageSlug'],
        'login' => '/account/login',
        'register' => '/account/register',
        'forgot' => '/account/password/forgot',
        'favorites' => '/favorites',
        'cookie-settings' => '/cookie-settings',
        'reviews-page' => '/product/kruzhka/reviews',
        'not-found' => '/no-such-page',
    ];
    $signed = [
        'account' => '/account',
        'account-orders' => '/account/orders',
        'account-order' => '/account/orders/'.$shop['orderUuid'],
        'account-profile' => '/account/profile',
        'account-addresses' => '/account/addresses',
        'account-notifications' => '/account/notifications',
        'account-security' => '/account/security',
        'account-exports' => '/account/exports',
        'account-reviews' => '/account/reviews',
        'account-checkout' => '/checkout',
    ];

    return [
        ...array_map(fn (string $url): array => [$url, false], $guest),
        ...array_map(fn (string $url): array => [$url, true], $signed),
    ];
}

/**
 * AX-08: account forms after a failed POST, with the validation errors on the page.
 *
 * @param  array<string, mixed>  $shop
 * @return array<string, string> name => HTML
 */
function a11yFormErrorPages(TestCase $test, array $shop): array
{
    $forms = [
        'register-errors' => ['customer.register', 'customer.register.store', false, ['email' => 'bad', 'password' => '1', 'password_confirmation' => '2']],
        'login-errors' => ['customer.login', 'customer.login.store', false, ['email' => 'bad']],
        'wholesale-errors' => ['customer.wholesale', 'customer.wholesale.store', true, ['inn' => '1', 'kpp' => '1', 'comment' => str_repeat('я', 2001)]],
    ];
    $pages = [];

    foreach ($forms as $name => [$page, $action, $signed, $input]) {
        $test->flushSession();
        app('auth')->forgetGuards();

        if ($signed) {
            signInCustomer($test, $shop['customer']);
        }

        $response = $test->from(route($page))->followingRedirects()->post(route($action), $input);
        $pages[$name] = (string) $response->assertOk()->getContent();
    }

    return $pages;
}

/**
 * The checkout of a zones method after a failed «Оформить»: errors on every field, the destination included. Needs
 * {@see a11yExtras()} (delivery zones).
 *
 * @param  array<string, mixed>  $shop
 */
function a11yCheckoutErrors(TestCase $test, array $shop): string
{
    $test->flushSession();
    app('auth')->forgetGuards();
    resetFormGuard();

    $component = livewireWithCart(CheckoutDestinationForm::class, $shop['cart'])
        ->set('delivery', 'zones')->set('destination.postal', 'abc')->call('submit');

    $component->assertHasErrors(['destination.region', 'destination.city', 'destination.postal', 'consent']);

    return (string) $component->html();
}

/**
 * Switches on the optional storefront features that add markup of their own: the banner with categories, the age gate,
 * the wishlist, back-in-stock forms, points, certificates and delivery zones.
 *
 * @param  array<string, mixed>  $shop
 * @return array<string, array{0: string, 1: bool}> name => [address, needs a signed-in customer]
 */
function a11yExtras(array $shop): array
{
    legalSettings(['cookie_mode' => CookieBannerMode::Choice, 'cookie_banner_enabled' => true]);
    ageGate();
    $catalog = app(CatalogSettings::class);
    $catalog->wishlist_enabled = true;
    $catalog->stock_subscriptions_enabled = true;
    $catalog->save();
    pointsOn();
    certificatesOn();
    givePoints($shop['customer'], 500);
    zonesShop();
    makeZone('Город', [['region', '77', '']], [[null, 300, 1, 2, null]]);
    Cache::flush();

    return [
        'x-home' => ['/', false],
        'x-product' => ['/product/kruzhka', false],
        'x-product-variants' => ['/product/futbolka', false],
        'x-product-out' => ['/product/pled', false],
        'x-cart' => ['/cart', false],
        'x-checkout' => ['/checkout', false],
        'x-cookie-settings' => ['/cookie-settings', false],
        'x-favorites' => ['/favorites', false],
        'x-account' => ['/account', true],
        'x-bonuses' => ['/account/bonuses', true],
        'x-account-checkout' => ['/checkout', true],
    ];
}
