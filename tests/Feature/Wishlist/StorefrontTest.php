<?php

declare(strict_types=1);

require_once __DIR__.'/Support.php';
require_once __DIR__.'/../../Support/telegram_miniapp.php';

use App\Enums\CategoryAccessMode;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Models\Category;
use App\Models\CustomerGroup;
use App\Models\Product;
use App\Models\TelegramAccount;
use App\Models\User;
use App\Models\WishlistItem;
use App\Services\Catalog\CatalogVersion;
use App\Services\Home\HomePageRenderer;
use App\Settings\AppearanceSettings;
use App\Support\TelegramMode;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The header and the content of the page without the things that differ per request anyway (CSRF tokens, Livewire ids
 * and snapshots).
 */
function wlStableHtml(string $html): string
{
    preg_match('#<header.*</main>#s', $html, $body);

    return (string) preg_replace(
        ['/name="_token" value="[^"]*"/', '/wire:(snapshot|effects|id)="[^"]*"/', '/data-csrf="[^"]*"/', '/csrfToken[^,}]*/'],
        '',
        $body[0] ?? '',
    );
}

/** @return list<string> */
function wlHeartTags(string $html): array
{
    preg_match_all('/<button type="button" data-wl-id="\d+"[^>]*>/s', $html, $matches);

    return $matches[0];
}

it('renders one identical hidden button per card for every visitor (WL-01, WL-05)', function (): void {
    $category = Category::factory()->create();
    $product = sellable(['category_id' => $category->id]);
    $other = sellable(['category_id' => $category->id]);

    foreach ([route('catalog.category', $category->slug), '/', route('search', ['q' => $product->name]), route('product.show', $product->slug)] as $url) {
        $html = $this->get($url)->assertOk()->getContent();
        $tags = wlHeartTags($html);

        expect($tags)->not->toBeEmpty($url)
            ->and($html)->toContain('data-wl="guest"');

        foreach ($tags as $tag) {
            expect($tag)->toContain('aria-pressed="false"')->toContain('hidden')->toContain('aria-label=');
        }

        $withCookie = wlWithCookie($this, [$product->id, $other->id])->get($url)->assertOk()->getContent();
        expect(wlStableHtml($withCookie))->toBe(wlStableHtml($html), $url);
        $this->unencryptedCookies = [];
    }
});

it('keeps the cached home page independent of a customer list and marks the customer on <html> only', function (): void {
    $product = sellable();
    $guest = $this->get('/')->getContent();

    $customer = signInCustomer($this, makeCustomer());
    WishlistItem::factory()->create(['customer_id' => $customer->id, 'product_id' => $product->id]);
    $html = $this->get('/')->assertOk()->getContent();

    expect($html)->toContain('data-wl="customer"')
        ->and(wlHeartTags($html))->toBe(wlHeartTags($guest));

    $cached = (string) (Cache::get(HomePageRenderer::cacheKey())['html'] ?? '');
    expect($cached)->not->toContain('aria-pressed="true"')->not->toContain('data-wl="');
});

it('has the heart in every card variant C1…C6 and the header icon in H1…H4 (WL-01, WL-07)', function (string $theme): void {
    $category = Category::factory()->create();
    sellable(['category_id' => $category->id]);
    $settings = app(AppearanceSettings::class);
    $settings->theme_id = $theme;
    $settings->theme_overrides = [];
    $settings->save();

    $html = $this->get(route('catalog.category', $category->slug))->assertOk()->getContent();

    expect(wlHeartTags($html))->toHaveCount(1)
        ->and(substr_count($html, 'data-wl-link'))->toBe(1)
        ->and($html)->toContain('data-wl-count hidden')->toContain('data-wl-toast');
})->with([
    // card variants C1…C6
    'arkada', 'pudra', 'ultrafiolet', 'volt', 'prays', 'modul',
    // header variants H1, H2 (H3 = volt, H4 = pudra above)
    'klassika', 'grafit',
]);

it('shows the page with cards newest first, private and noindex (WL-06)', function (): void {
    [$old, $new] = [sellable(['name' => 'Давний выбор']), sellable(['name' => 'Свежий выбор'])];

    $response = wlWithCookie($this, [$new->id, $old->id])->get(route('favorites'))
        ->assertOk()
        ->assertSeeInOrder(['Свежий выбор', 'Давний выбор'])
        ->assertSee('data-wl-login-hint', false)
        ->assertSee('<meta name="robots" content="noindex,nofollow">', false);

    expect($response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store')
        ->and($response->headers->get('X-Robots-Tag'))->toContain('noindex');

    $this->unencryptedCookies = [];
    $this->get(route('favorites'))->assertSee('data-wl-empty', false)->assertSee(route('catalog.index'));
    $this->get(route('sitemap'))->assertDontSee('/favorites', false);
});

it('drops invisible ids from the guest cookie when the page opens (WL-06)', function (): void {
    $hidden = Category::factory()->create();
    $visible = sellable(['name' => 'Открытый']);
    $secret = sellable(['category_id' => $hidden->id, 'name' => 'Секретный']);
    $off = sellable(['is_active' => false]);
    configureGuest([], CategoryAccessMode::AllExcept, [$hidden]);

    $response = wlWithCookie($this, [$secret->id, $visible->id, $off->id])->get(route('favorites'))
        ->assertOk()->assertSee('Открытый')->assertDontSee('Секретный');

    expect(wlCookieValue($response))->toBe((string) $visible->id);
});

it('pages 24 per page', function (): void {
    $ids = Product::factory()->count(30)->create()->pluck('id')->all();

    $first = wlWithCookie($this, $ids)->get(route('favorites'))->assertOk()->getContent();
    $second = wlWithCookie($this, $ids)->get(route('favorites', ['page' => 2]))->assertOk()->getContent();

    expect(wlHeartTags($first))->toHaveCount(24)->and(wlHeartTags($second))->toHaveCount(6);
});

it('shows the prices of the viewer group, a hidden product only to the group that sees it (WL-06, WL-11)', function (): void {
    $category = Category::factory()->create();
    $product = sellable(['category_id' => $category->id, 'base_price' => '1000.00', 'name' => 'Опт и розница']);
    $wholesale = CustomerGroup::factory()->create();
    gpTier($product, $wholesale, 1, '777.00');
    configureGuest([], CategoryAccessMode::AllExcept, [$category]);
    CatalogVersion::bump();

    wlWithCookie($this, [$product->id])->get(route('favorites'))->assertDontSee('Опт и розница');

    $customer = signInCustomer($this, makeCustomer(['customer_group_id' => $wholesale->id]));
    WishlistItem::factory()->create(['customer_id' => $customer->id, 'product_id' => $product->id]);
    nextRequest();
    $this->unencryptedCookies = [];

    $this->get(route('favorites'))->assertOk()->assertSee('Опт и розница')->assertSee('777');
});

it('stays within 30 queries with a full page of favorites (NF-67)', function (): void {
    $products = Product::factory()->count(24)->create();
    $customer = signInCustomer($this, makeCustomer());

    foreach ($products as $product) {
        WishlistItem::factory()->create(['customer_id' => $customer->id, 'product_id' => $product->id]);
    }

    DB::enableQueryLog();
    $this->get(route('favorites'))->assertOk();
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($count)->toBeLessThanOrEqual(30);
});

it('adds the icon to the Mini App top bar, the cabinet entries and the account menu (WL-07)', function (): void {
    connectTelegramBot(['miniapp_enabled' => true]);
    $session = [TelegramMode::SESSION_KEY => true, TelegramMode::USER_KEY => 777, TelegramMode::ACCOUNT_KEY => TelegramAccount::factory()->create(['telegram_user_id' => 777])->id];
    $product = sellable();

    $html = $this->withSession($session)->get('/')->assertOk()->getContent();
    expect($html)->toContain('data-tg-topbar')->toContain('data-wl-link')->toContain('data-wl="guest"');

    $this->get(route('tg.me'))->assertOk()->assertSee('data-wl-cabinet', false);
    $this->get(route('favorites'))->assertOk()->assertSee('data-tg-topbar', false);

    signInCustomer($this, makeCustomer());
    $html = $this->get(route('account'))->assertOk()->getContent();
    expect($html)->toContain('data-wl-cabinet')->toContain(route('favorites'));
    expect($product->exists)->toBeTrue();
});

it('counts the signed-in customers in the hidden admin column and on the product form (WL-10)', function (): void {
    $product = sellable();
    WishlistItem::factory()->count(2)->create(['product_id' => $product->id]);
    $this->actingAs(User::factory()->admin()->create());

    $component = Livewire\Livewire::test(ListProducts::class);
    $column = $component->instance()->getTable()->getColumn('wishlist_items_count');

    expect($column->isToggledHiddenByDefault())->toBeTrue()->and($column->isSortable())->toBeTrue();

    $component->toggleAllTableColumns()
        ->sortTable('wishlist_items_count')
        ->assertTableColumnStateSet('wishlist_items_count', 2, $product);

    Livewire\Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->assertSee(__('wishlist.admin.column').': 2');
});
