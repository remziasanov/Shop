<?php

declare(strict_types=1);

use App\Enums\CategoryAccessMode;
use App\Models\Category;
use App\Models\CustomerGroup;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Settings\AppearanceSettings;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * @return list<int> ids the fragment reports, in order
 */
function rvFound(string $html): array
{
    preg_match('/data-rv-found="([\d,]*)"/', $html, $found);

    return array_values(array_map(intval(...), array_filter(explode(',', $found[1] ?? ''))));
}

it('returns the cards in the requested order, only visible ones, as a private fragment (RL-07, RL-08)', function (): void {
    [$a, $b, $c] = Product::factory()->count(3)->create()->all();
    $inactive = Product::factory()->inactive()->create();
    $deleted = Product::factory()->create();
    $deleted->delete();
    $secret = Category::factory()->create();
    $hidden = Product::factory()->inCategory($secret)->create(['name' => 'Секретный товар', 'age_restriction' => '18']);
    configureGuest([], CategoryAccessMode::AllExcept, [$secret]);

    $response = $this->get('/products/cards?ids='.implode(',', [$c->id, $inactive->id, $a->id, $hidden->id, $deleted->id, 999999, $b->id, $c->id]))
        ->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex')
        ->assertDontSee('Секретный товар')
        ->assertDontSee('<html', false);

    expect(rvFound($response->getContent()))->toBe([$c->id, $a->id, $b->id])
        ->and($response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store');

    // The wholesaler gets the hidden one by the same link, blurred by the age rules (RL-08, AG-05).
    signInCustomer($this, makeCustomer(['customer_group_id' => CustomerGroup::factory()->create()->id]));
    nextRequest();
    $this->get('/products/cards?ids='.$hidden->id)->assertOk()->assertSee('Секретный товар')->assertSee('data-age="18"', false);
});

it('accepts at most 12 ids of digits only (RL-07)', function (): void {
    $ids = Product::factory()->count(12)->create()->modelKeys();

    $response = $this->get('/products/cards?ids='.implode(',', $ids))->assertOk();
    expect(rvFound($response->getContent()))->toBe($ids);

    foreach (['', 'abc', '1;2', '1,,2', '1,2,', '-1', '1.5', '9999999999999999999', implode(',', range(1, 13))] as $bad) {
        $this->get('/products/cards?ids='.$bad)->assertStatus(422);
    }

    $this->get('/products/cards')->assertStatus(422);
    $this->get('/products/cards?ids[]=1')->assertStatus(422);
});

it('is limited to 30 requests a minute per client network (RL-07)', function (): void {
    $product = Product::factory()->create();

    foreach (range(1, 30) as $i) {
        $this->get('/products/cards?ids='.$product->id)->assertOk();
    }

    $this->get('/products/cards?ids='.$product->id)->assertStatus(429);
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->get('/products/cards?ids='.$product->id)->assertOk();
});

it('costs no more than 6 queries for a full list (NF-67)', function (): void {
    $products = Product::factory()->count(12)->create();
    $products->each(fn (Product $p) => ProductImage::factory()->create(['product_id' => $p->id]));
    $url = '/products/cards?ids='.implode(',', $products->modelKeys());

    $this->get($url)->assertOk();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->get($url)->assertOk();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect(count($queries))->toBeLessThanOrEqual(6, implode("\n", array_column($queries, 'query')));
});

it('counts the queries of a signed-in customer of a group with prices and no layout data (NF-67)', function (bool $variants, int $expected): void {
    $products = Product::factory()->count(12)->create(['stock_qty' => 3]);
    $products->each(fn (Product $p) => ProductImage::factory()->create(['product_id' => $p->id]));
    $group = CustomerGroup::factory()->create();
    gpTier($products[0], $group, 1, '555.00');

    if ($variants) {
        $products[1]->forceFill(['has_variants' => true])->save();
        ProductVariant::factory()->create(['product_id' => $products[1]->id]);
    }

    signInCustomer($this, makeCustomer(['customer_group_id' => $group->id]));
    $url = '/products/cards?ids='.implode(',', $products->modelKeys());
    nextRequest();
    $this->get($url)->assertOk();
    nextRequest();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->get($url)->assertOk()->assertSee(Money::format(55500));
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    expect(implode("\n", $queries))->not->toContain('customer_notifications')
        ->and(count($queries))->toBe($expected, implode("\n", $queries));
})->with([
    'simple cards' => [false, 6],
    'a card with variants' => [true, 7],
]);

it('renders the card variants C1…C6 with their buttons and hearts in the fragment (RL-07)', function (string $theme, string $card): void {
    $product = Product::factory()->create(['stock_qty' => 3, 'price_on_request' => false]);
    $settings = app(AppearanceSettings::class);
    $settings->theme_id = $theme;
    $settings->theme_overrides = [];
    $settings->save();

    $this->get('/products/cards?ids='.$product->id)
        ->assertOk()
        ->assertSee('data-card-grid="'.$card.'"', false)
        ->assertSee('x-data="cardAdd"', false)
        ->assertSee('data-wl-id="'.$product->id.'"', false);
})->with([
    'C1' => ['default', 'C1'],
    'C2' => ['pudra', 'C2'],
    'C3' => ['ultrafiolet', 'C3'],
    'C4' => ['volt', 'C4'],
    'C5' => ['prays', 'C5'],
    'C6' => ['modul', 'C6'],
]);

it('keeps the new storefront templates on theme tokens (TH-06)', function (): void {
    $files = [
        'storefront/partials/related-block.blade.php', 'storefront/partials/recently-viewed.blade.php',
        'storefront/product/related.blade.php', 'storefront/product/cards-fragment.blade.php', 'livewire/storefront/cart-related.blade.php',
    ];

    foreach ($files as $file) {
        $source = (string) file_get_contents(resource_path('views/'.$file));

        expect(preg_match('/#[0-9a-fA-F]{3,8}\b|\b(?:bg|text|border)-(?:gray|slate|red|blue|green|white|black|zinc|neutral)\b/', $source))->toBe(0, $file);
    }
});
