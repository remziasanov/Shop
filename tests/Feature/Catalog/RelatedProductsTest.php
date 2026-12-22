<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Enums\CategoryAccessMode;
use App\Enums\ProductRelationType;
use App\Exceptions\ProductRelationException;
use App\Filament\Pages\Settings\ManageCatalogSettings;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Livewire\Storefront\CartPage;
use App\Livewire\Storefront\CartRelated;
use App\Models\AdminAuditEntry;
use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Category;
use App\Models\CustomerGroup;
use App\Models\Product;
use App\Models\ProductAttributeValue;
use App\Models\ProductImage;
use App\Models\ProductRelation;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Access\ViewerContext;
use App\Services\Cart\CartService;
use App\Services\Catalog\CatalogVersion;
use App\Services\Catalog\ProductDuplicator;
use App\Services\Catalog\ProductRelationService;
use App\Services\Catalog\RelatedProducts;
use App\Settings\CatalogSettings;
use App\Support\Money;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

beforeEach(function (): void {
    $this->category = Category::factory()->create();
});

function rlProduct(string $name, ?Category $category = null, array $attributes = []): Product
{
    return Product::factory()
        ->inCategory($category ?? test()->category)
        ->create(['name' => $name, 'base_price' => '1000.00', 'stock_qty' => 5, ...$attributes]);
}

function rlLink(Product $product, Product $related, ProductRelationType $type, int $order = 0): void
{
    ProductRelation::factory()->create([
        'product_id' => $product->id,
        'related_product_id' => $related->id,
        'type' => $type,
        'sort_order' => $order,
    ]);
    CatalogVersion::bump();
}

function rlSignInWholesaler(TestCase $test, ?CustomerGroup $group = null): void
{
    $group ??= CustomerGroup::factory()->create();
    signInCustomer($test, makeCustomer(['customer_group_id' => $group->id]));
    nextRequest();
}

/**
 * Gives the products the list value of one characteristic.
 */
function rlValue(AttributeValue $value, Product ...$products): void
{
    foreach ($products as $product) {
        ProductAttributeValue::factory()->create([
            'product_id' => $product->id,
            'attribute_id' => $value->attribute_id,
            'attribute_value_id' => $value->id,
        ]);
    }

    CatalogVersion::bump();
}

/**
 * Names of the cards of one block of the page, in their order.
 *
 * @return list<string>
 */
function rlBlock(string $html, string $block): array
{
    if (preg_match('/<section[^>]*data-related="'.$block.'".*?<\/section>/s', $html, $section) !== 1) {
        return [];
    }

    preg_match_all('/<article.*?<\/article>/s', $section[0], $cards);

    return array_map(function (string $card): string {
        preg_match('/RL-[\p{L}\d-]+/u', $card, $name);

        return $name[0] ?? '';
    }, $cards[0]);
}

function rlPage(Product $product): string
{
    return test()->get(route('product.show', $product->slug))->assertOk()->getContent();
}

it('shows the manual links of both types in their order, «bought together» first (RL-01)', function (): void {
    $product = rlProduct('RL-main');
    $first = rlProduct('RL-first');
    $second = rlProduct('RL-second');
    $pinned = rlProduct('RL-pinned', Category::factory()->create());
    rlLink($product, $second, ProductRelationType::BoughtTogether, 1);
    rlLink($product, $first, ProductRelationType::BoughtTogether, 0);
    rlLink($product, $pinned, ProductRelationType::Similar);

    $html = rlPage($product);

    expect(rlBlock($html, 'bought-together'))->toBe(['RL-first', 'RL-second'])
        ->and(rlBlock($html, 'similar')[0])->toBe('RL-pinned')
        ->and(strpos($html, 'data-related="bought-together"'))->toBeLessThan(strpos($html, 'data-related="similar"'))
        ->and(strpos($html, 'data-related="similar"'))->toBeLessThan(strpos($html, 'data-rv-url'));

    // JSON-LD does not list related products (RL-08).
    preg_match_all('/<script type="application\/ld\+json">.*?<\/script>/s', $html, $ld);
    expect(implode('', $ld[0]))->not->toContain('RL-first');
});

it('switches each block off by its setting and hides empty blocks (RL-01, NF-68)', function (): void {
    $product = rlProduct('RL-main');
    $bought = rlProduct('RL-bought');
    $sibling = rlProduct('RL-sibling');
    rlLink($product, $bought, ProductRelationType::BoughtTogether);

    $settings = app(CatalogSettings::class);
    $settings->bought_together_enabled = false;
    $settings->auto_similar_enabled = false;
    $settings->recently_viewed_enabled = false;
    $settings->save();

    $this->get(route('product.show', $product->slug))
        ->assertOk()
        ->assertDontSee('data-related=', false)
        ->assertDontSee('data-rv', false)
        ->assertDontSee('RL-sibling');
    $this->get(route('cart'))->assertDontSee('data-rv', false);
    $this->get('/products/cards?ids='.$sibling->id)->assertNotFound();
});

it('unhides the four switches on the settings page (NF-68)', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    $page = Livewire::test(ManageCatalogSettings::class);

    foreach (['bought_together_enabled', 'auto_similar_enabled', 'recently_viewed_enabled', 'cart_related_enabled'] as $field) {
        $page->assertFormFieldIsVisible($field);
    }
});

it('saves links with limits, self links refused and «both directions» (RL-02, RL-03)', function (): void {
    $service = app(ProductRelationService::class);
    $product = rlProduct('RL-main');
    $others = Product::factory()->count(13)->inCategory($this->category)->create();
    $type = ProductRelationType::BoughtTogether;

    expect(fn () => $service->sync($product, $type, [$product->id]))->toThrow(ProductRelationException::class)
        ->and(fn () => $service->sync($product, $type, $others->modelKeys()))->toThrow(ProductRelationException::class)
        ->and(ProductRelation::query()->count())->toBe(0);

    // A full list gets no link back, the others do; duplicates and unknown ids are dropped.
    $full = $others[0];
    $service->sync($full, $type, $others->slice(1, 12)->modelKeys());
    $version = CatalogVersion::current();
    $service->sync($product, $type, [$others[1]->id, $full->id, $others[1]->id, 999999], true);

    expect($service->relatedIds($product, $type))->toBe([$others[1]->id, $full->id])
        ->and($service->relatedIds($others[1], $type))->toBe([$product->id])
        ->and($service->relatedIds($full, $type))->toHaveCount(12)->not->toContain($product->id)
        ->and($service->relatedIds($others[1], ProductRelationType::Similar))->toBe([])
        ->and(CatalogVersion::current())->not->toBe($version)
        ->and(AdminAuditEntry::query()->where('action', AuditAction::ProductRelationsChanged->value)->count())->toBe(2);

    // Nothing changed: no journal entry. Removing a link keeps the opposite one.
    $service->sync($product, $type, [$others[1]->id, $full->id]);
    $service->sync($product, $type, []);

    expect(AdminAuditEntry::query()->where('action', AuditAction::ProductRelationsChanged->value)->count())->toBe(3)
        ->and($service->relatedIds($others[1], $type))->toBe([$product->id]);
});

it('edits both lists on the «Связанные товары» tab of the product form (RL-03)', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    $product = rlProduct('RL-main');
    $bought = rlProduct('RL-bought');
    $similar = rlProduct('RL-similar', attributes: ['is_active' => false]);
    rlLink($product, $similar, ProductRelationType::Similar);

    $page = Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->assertSee('Связанные товары')
        ->assertSee('RL-similar (выключен)');

    expect(collect($page->get('data.related_similar'))->pluck('product_id')->map(fn (mixed $id): int => (int) $id)->values()->all())->toBe([$similar->id]);

    $page->set('data.related_bought_together', ['a' => ['product_id' => $bought->id]])
        ->set('data.related_both_ways', true)
        ->call('save')
        ->assertHasNoFormErrors();

    $service = app(ProductRelationService::class);

    expect($service->relatedIds($product, ProductRelationType::BoughtTogether))->toBe([$bought->id])
        ->and($service->relatedIds($product, ProductRelationType::Similar))->toBe([$similar->id])
        ->and($service->relatedIds($bought, ProductRelationType::BoughtTogether))->toBe([$product->id])
        ->and($service->relatedIds($similar, ProductRelationType::Similar))->toBe([$product->id])
        ->and($page->get('data.related_both_ways'))->toBeFalse();

    // The product itself cannot be chosen.
    $page->set('data.related_bought_together', ['a' => ['product_id' => $product->id]])
        ->call('save')
        ->assertHasFormErrors();
});

it('copies the links of a duplicated product, not the links pointing to it (RL-03)', function (): void {
    $product = rlProduct('RL-main');
    $bought = rlProduct('RL-bought');
    $other = rlProduct('RL-other');
    rlLink($product, $bought, ProductRelationType::BoughtTogether);
    rlLink($other, $product, ProductRelationType::Similar);

    $copy = app(ProductDuplicator::class)->duplicate($product);
    $service = app(ProductRelationService::class);

    expect($service->relatedIds($copy, ProductRelationType::BoughtTogether))->toBe([$bought->id])
        ->and(ProductRelation::query()->where('related_product_id', $copy->id)->count())->toBe(0);
});

it('ranks automatic picks by shared list values within the category, after the manual ones (RL-04)', function (): void {
    $product = rlProduct('RL-main');
    $one = rlProduct('RL-one', attributes: ['sort_order' => 1]);
    $two = rlProduct('RL-two', attributes: ['sort_order' => 2]);
    $alsoOne = rlProduct('RL-also', attributes: ['sort_order' => 2]);
    $manual = rlProduct('RL-manual', attributes: ['sort_order' => 9]);
    $none = rlProduct('RL-none');
    $inactive = rlProduct('RL-inactive', attributes: ['is_active' => false]);
    $foreign = rlProduct('RL-foreign', Category::factory()->create());

    $color = AttributeValue::factory()->create(['attribute_id' => Attribute::factory()->create()->id]);
    $size = AttributeValue::factory()->create(['attribute_id' => Attribute::factory()->create()->id]);
    rlValue($color, $product, $one, $two, $alsoOne, $manual, $inactive, $foreign);
    rlValue($size, $product, $two);
    rlLink($product, $manual, ProductRelationType::Similar);

    $ids = app(RelatedProducts::class)->ids($product);

    expect($ids['similar'])->toBe([$manual->id, $two->id, $one->id, $alsoOne->id])
        ->and($ids['fallback'])->toBe([$none->id, $one->id, $alsoOne->id, $two->id])
        ->and(rlBlock(rlPage($product), 'similar'))->toBe(['RL-manual', 'RL-two', 'RL-one', 'RL-also']);
});

it('caps the automatic candidates at 24 (RL-04)', function (): void {
    $product = rlProduct('RL-main');
    $others = Product::factory()->count(26)->inCategory($this->category)->create();
    rlValue(AttributeValue::factory()->create(), $product, ...$others->all());

    expect(app(RelatedProducts::class)->ids($product)['similar'])->toHaveCount(24);
});

it('completes fewer than 4 similar products by the category rule (RL-05)', function (): void {
    $product = rlProduct('RL-main');
    $match = rlProduct('RL-match', attributes: ['sort_order' => 5]);
    $a = rlProduct('RL-a', attributes: ['sort_order' => 1]);
    $b = rlProduct('RL-b', attributes: ['sort_order' => 2]);
    rlValue(AttributeValue::factory()->create(), $product, $match);

    expect(rlBlock(rlPage($product), 'similar'))->toBe(['RL-match', 'RL-a', 'RL-b']);
});

it('puts products in stock first and shows at most 8 (RL-05)', function (): void {
    $product = rlProduct('RL-main');
    $links = [];

    foreach (range(1, 10) as $i) {
        $links[] = rlProduct("RL-{$i}", attributes: ['stock_qty' => $i === 1 ? 0 : 5]);
        rlLink($product, $links[$i - 1], ProductRelationType::BoughtTogether, $i);
    }

    expect(rlBlock(rlPage($product), 'bought-together'))->toBe(['RL-2', 'RL-3', 'RL-4', 'RL-5', 'RL-6', 'RL-7', 'RL-8', 'RL-9']);
});

it('caches only ids, one entry for all groups, keyed by the catalog version (RL-05)', function (): void {
    $product = rlProduct('RL-main');
    $first = rlProduct('RL-first');
    rlLink($product, $first, ProductRelationType::BoughtTogether);

    rlPage($product);
    $key = RelatedProducts::cacheKey($product->id);
    $cached = Cache::get($key);

    expect($key)->toBe('related:'.$product->id.':'.CatalogVersion::current())
        ->and($cached)->toBe(['bought_together' => [$first->id], 'similar' => [], 'fallback' => []]);

    // A change of the catalog gives a new key and a new list.
    $added = rlProduct('RL-added');

    expect(RelatedProducts::cacheKey($product->id))->not->toBe($key)
        ->and(app(RelatedProducts::class)->ids($product)['fallback'])->toBe([$added->id]);
});

it('never shows a product of a category hidden from the group, although the cache is shared (RL-08)', function (): void {
    $secret = Category::factory()->create();
    $product = rlProduct('RL-main');
    $hidden = rlProduct('RL-hidden', $secret);
    rlLink($product, $hidden, ProductRelationType::BoughtTogether);
    rlLink($product, $hidden, ProductRelationType::Similar);
    configureGuest([], CategoryAccessMode::AllExcept, [$secret]);

    // The wholesaler warms the cache first.
    rlSignInWholesaler($this);
    expect(rlBlock(rlPage($product), 'bought-together'))->toBe(['RL-hidden']);
    $this->flushSession();
    nextRequest();

    $this->get(route('product.show', $product->slug))->assertOk()->assertDontSee('RL-hidden');
    $this->get('/products/cards?ids='.$hidden->id)->assertOk()->assertDontSee('RL-hidden');

    $token = cartWith($product);
    $this->withCookie(CartService::COOKIE, $token->token)->get(route('cart'))->assertOk()->assertDontSee('RL-hidden');
});

it('shows the prices of the viewer\'s group in the blocks, the cart and the fragment (RL-05)', function (): void {
    $product = rlProduct('RL-main');
    $related = rlProduct('RL-related');
    rlLink($product, $related, ProductRelationType::BoughtTogether);
    $group = CustomerGroup::factory()->create();
    gpTier($related, $group, 1, '777.00');
    CatalogVersion::bump();

    $this->get(route('product.show', $product->slug))->assertSee(Money::format(100000))->assertDontSee(Money::format(77700));

    rlSignInWholesaler($this, $group);
    expect(rlPage($product))->toContain(Money::format(77700));
    $this->get('/products/cards?ids='.$related->id)->assertSee(Money::format(77700));
    expect(Cache::get(RelatedProducts::cacheKey($product->id))['bought_together'])->toBe([$related->id]);
});

it('collects «bought together» of the cart positions without what is in the cart, up to 4 (RL-06)', function (): void {
    $phone = rlProduct('RL-phone');
    $case = rlProduct('RL-case');
    $glass = rlProduct('RL-glass');
    $charger = rlProduct('RL-charger');
    $cable = rlProduct('RL-cable');
    $strap = rlProduct('RL-strap');
    $stand = rlProduct('RL-stand');
    rlLink($phone, $case, ProductRelationType::BoughtTogether, 0);
    rlLink($phone, $glass, ProductRelationType::BoughtTogether, 1);
    rlLink($phone, $charger, ProductRelationType::BoughtTogether, 2);
    rlLink($case, $glass, ProductRelationType::BoughtTogether, 0);
    rlLink($case, $cable, ProductRelationType::BoughtTogether, 1);
    rlLink($case, $strap, ProductRelationType::BoughtTogether, 2);
    rlLink($case, $stand, ProductRelationType::Similar, 0);

    $names = fn (array $ids): array => array_map(fn (Product $p): string => $p->name, app(RelatedProducts::class)->forCart($ids));

    expect($names([$phone->id, $case->id]))->toBe(['RL-glass', 'RL-charger', 'RL-cable', 'RL-strap'])
        ->and($names([]))->toBe([]);

    $settings = app(CatalogSettings::class);
    $settings->cart_related_enabled = false;
    $settings->save();
    app()->forgetInstance(RelatedProducts::class);

    expect($names([$phone->id]))->toBe([]);
});

it('shows the cart block and does not run it again when a quantity changes (RL-06, NF-67)', function (): void {
    $product = rlProduct('RL-main');
    $extra = rlProduct('RL-extra');
    ProductImage::factory()->create(['product_id' => $extra->id]);
    rlLink($product, $extra, ProductRelationType::BoughtTogether);
    $cart = cartWith($product);

    $this->withCookie(CartService::COOKIE, $cart->token)
        ->get(route('cart'))
        ->assertOk()
        ->assertSee('data-related="cart-bought-together"', false)
        ->assertSee('RL-extra');

    $component = Livewire::withCookie(CartService::COOKIE, $cart->token)->test(CartPage::class);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $component->set('qtys.'.$product->id.'_0', 3);
    $relationQueries = array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'product_relations'));
    DB::disableQueryLog();

    expect($relationQueries)->toBe([]);

    Livewire::test(CartRelated::class, ['productIds' => [$product->id]])->assertSee('RL-extra');

    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::test(CartRelated::class, ['productIds' => [$product->id]]);
    $queries = array_filter(DB::getQueryLog(), fn (array $query): bool => preg_match('/from .(products|product_images|product_relations)./', $query['query']) === 1);
    DB::disableQueryLog();

    expect(count($queries))->toBeLessThanOrEqual(3);
});

it('keeps the query budget of a product page with all blocks and of the cart (NF-67)', function (): void {
    $product = rlProduct('RL-main');
    $others = Product::factory()->count(16)->inCategory($this->category)->create();
    $others->each(fn (Product $p) => ProductImage::factory()->create(['product_id' => $p->id]));
    $others->take(8)->each(fn (Product $p, int $i) => rlLink($product, $p, ProductRelationType::BoughtTogether, $i));
    $cart = cartWith($product);

    rlPage($product);

    DB::flushQueryLog();
    DB::enableQueryLog();
    rlPage($product);
    $page = DB::getQueryLog();
    DB::flushQueryLog();
    $this->withCookie(CartService::COOKIE, $cart->token)->get(route('cart'))->assertOk();
    $cartQueries = count(DB::getQueryLog());
    DB::disableQueryLog();

    $blocks = array_filter($page, fn (array $query): bool => str_contains($query['query'], 'product_relations') || str_contains($query['query'], 'product_attribute_values as candidate_values'));

    expect(count($page))->toBeLessThanOrEqual(30)
        ->and($blocks)->toBe([])
        ->and($cartQueries)->toBeLessThanOrEqual(30);
});

it('does not repeat in «similar» what «bought together» shows (RL-01)', function (): void {
    $product = rlProduct('RL-main');
    $both = rlProduct('RL-both');
    $other = rlProduct('RL-other');
    rlLink($product, $both, ProductRelationType::BoughtTogether);
    rlLink($product, $both, ProductRelationType::Similar);
    rlLink($product, $other, ProductRelationType::Similar);

    $html = rlPage($product);

    expect(rlBlock($html, 'bought-together'))->toBe(['RL-both'])
        ->and(rlBlock($html, 'similar'))->toBe(['RL-other']);

    // With the first block switched off the product is offered as similar.
    $settings = app(CatalogSettings::class);
    $settings->bought_together_enabled = false;
    $settings->save();

    expect(rlBlock(rlPage($product), 'similar'))->toBe(['RL-both', 'RL-other']);
});

it('costs two queries for the blocks of a product page, three with a card that has variants, for retail and for group prices (NF-67)', function (string $viewer, bool $variants): void {
    $product = rlProduct('RL-main');
    $bought = rlProduct('RL-bought', attributes: ['has_variants' => $variants]);
    // One «similar» match and a sibling: the top-up of the category is used too.
    $match = rlProduct('RL-match');
    $sibling = rlProduct('RL-sibling');
    rlValue(AttributeValue::factory()->create(), $product, $match);
    rlLink($product, $bought, ProductRelationType::BoughtTogether);

    foreach ([$product, $bought, $match, $sibling] as $item) {
        ProductImage::factory()->create(['product_id' => $item->id]);
    }

    if ($variants) {
        ProductVariant::factory()->create(['product_id' => $bought->id]);
    }

    if ($viewer === 'group') {
        $group = CustomerGroup::factory()->create();
        gpTier($product, $group, 1, '900.00');
        gpTier($sibling, $group, 1, '555.00');
        rlSignInWholesaler($this, $group);
    }

    $count = function () use ($product): array {
        CatalogVersion::bump();
        rlPage($product);
        nextRequest();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $html = rlPage($product);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();
        nextRequest();

        return [$queries, $html];
    };

    [$with, $html] = $count();

    if ($viewer === 'group') {
        expect($html)->toContain(Money::format(55500))->toContain(Money::format(90000));
    }

    expect(rlBlock($html, 'similar'))->toHaveCount(2);

    $settings = app(CatalogSettings::class);
    $settings->bought_together_enabled = false;
    $settings->auto_similar_enabled = false;
    $settings->save();

    [$without, $html] = $count();

    expect($html)->not->toContain('data-related=')
        ->and($with - $without)->toBe($variants ? 3 : 2);
})->with([
    'retail' => ['retail', false],
    'retail, variants' => ['retail', true],
    'group prices' => ['group', false],
    'group prices, variants' => ['group', true],
]);

it('counts the queries of the cart block for retail and for group prices (NF-67)', function (string $viewer, int $expected): void {
    $product = rlProduct('RL-main');
    $extra = rlProduct('RL-extra');
    ProductImage::factory()->create(['product_id' => $extra->id]);
    rlLink($product, $extra, ProductRelationType::BoughtTogether);

    if ($viewer === 'group') {
        $group = CustomerGroup::factory()->create();
        gpTier($extra, $group, 1, '555.00');
        rlSignInWholesaler($this, $group);
        app(ViewerContext::class)->actingAs($group->newQuery()->withPriceData()->findOrFail($group->id));
    }

    Livewire::test(CartRelated::class, ['productIds' => [$product->id]]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::test(CartRelated::class, ['productIds' => [$product->id]])->assertSee('RL-extra');
    $queries = array_filter(DB::getQueryLog(), fn (array $query): bool => preg_match('/from .(products|product_images|product_relations|product_variants|product_price_tiers|product_group_prices_final)./', $query['query']) === 1);
    DB::disableQueryLog();

    expect($queries)->toHaveCount($expected);
})->with([
    'retail' => ['retail', 2],
    'group prices' => ['group', 4],
]);
