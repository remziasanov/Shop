<?php

declare(strict_types=1);

use App\Enums\BundlePriceMode;
use App\Enums\SalesMode;
use App\Models\Cart;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Bundles\BundleEditor;
use App\Services\Cart\CartService;
use App\Settings\CatalogSettings;

/**
 * Switches bundles on.
 *
 * @param  array<string, mixed>  $values
 */
function bundlesOn(array $values = []): CatalogSettings
{
    $settings = app(CatalogSettings::class);

    foreach (['bundles_enabled' => true, ...$values] as $key => $value) {
        $settings->{$key} = $value;
    }

    $settings->save();

    return $settings;
}

/**
 * A bundle saved through BundleEditor.
 *
 * @param  list<array{Product|ProductVariant, int}>  $parts
 * @param  array<string, mixed>  $attributes
 */
function makeBundle(array $parts, BundlePriceMode $mode = BundlePriceMode::Percent, ?string $discount = '10', array $attributes = []): Product
{
    $bundle = Product::factory()->bundle()->inCategory(Category::factory()->create())->create(array_merge([
        'base_price' => '1000.00', 'sales_mode' => SalesMode::Both,
    ], $attributes));

    app(BundleEditor::class)->save($bundle, array_map(fn (array $part): array => [
        'unit' => $part[0] instanceof ProductVariant ? 'v:'.$part[0]->id : 'p:'.$part[0]->id,
        'qty' => $part[1],
    ], $parts), $mode, $discount);

    return $bundle->refresh();
}

/**
 * Scenario 47: a cezve, coffee and a spoon with their set «−10 %».
 *
 * @return array{bundle: Product, turka: Product, coffee: Product, spoon: Product}
 */
function coffeeSet(): array
{
    bundlesOn();
    $turka = sellable(['name' => 'Турка', 'sku' => 'TURKA', 'base_price' => '1290.00', 'stock_qty' => 5, 'cost_price' => '700.00']);
    $coffee = sellable(['name' => 'Кофе 250 г', 'sku' => 'COFFEE', 'base_price' => '640.00', 'stock_qty' => 7, 'cost_price' => '400.00']);
    $spoon = sellable(['name' => 'Ложка', 'sku' => 'SPOON', 'base_price' => '180.00', 'stock_qty' => 20, 'cost_price' => '40.00']);
    $bundle = makeBundle([[$turka, 1], [$coffee, 2], [$spoon, 1]], attributes: ['name' => 'Набор для кофе', 'sku' => 'NABOR-KOFE']);

    return compact('bundle', 'turka', 'coffee', 'spoon');
}

/**
 * Switches the choice of variants inside bundles on (BN-56).
 *
 * @param  array<string, mixed>  $values
 */
function choiceOn(array $values = []): CatalogSettings
{
    return bundlesOn(['bundle_choice_enabled' => true, ...$values]);
}

/**
 * Scenario 51: a scarf and a T-shirt whose size the buyer picks (S, M, L at 1 500; stock 0, 2, 5), «−10 %».
 *
 * @return array{bundle: Product, scarf: Product, shirt: Product, s: ProductVariant, m: ProductVariant, l: ProductVariant}
 */
function choiceSet(array $shirtStock = [0, 2, 5]): array
{
    choiceOn();
    $scarf = sellable(['name' => 'Шарф', 'sku' => 'SCARF', 'base_price' => '1500.00', 'stock_qty' => 20]);
    $size = optionWith('Размер', ['S', 'M', 'L']);
    $shirt = variantCard(['name' => 'Футболка', 'sku' => 'SHIRT', 'base_price' => '1500.00'], $size);
    [$s, $m, $l] = array_map(
        fn (int $i): ProductVariant => variantOf($shirt, [$size->values[$i]], ['sku' => 'SHIRT-'.['S', 'M', 'L'][$i], 'base_price' => '1500.00', 'stock_qty' => $shirtStock[$i], 'sort_order' => $i]),
        [0, 1, 2],
    );
    $bundle = makeChoiceBundle([['unit' => 'p:'.$scarf->id, 'qty' => 1], ['unit' => 'c:'.$shirt->id, 'qty' => 1]], ['name' => 'Набор болельщика', 'sku' => 'FAN']);

    return ['bundle' => $bundle, 'scarf' => $scarf->refresh(), 'shirt' => $shirt->refresh(), 's' => $s->refresh(), 'm' => $m->refresh(), 'l' => $l->refresh()];
}

/**
 * @param  list<array<string, mixed>>  $rows
 * @param  array<string, mixed>  $attributes
 */
function makeChoiceBundle(array $rows, array $attributes = [], BundlePriceMode $mode = BundlePriceMode::Percent, ?string $discount = '10'): Product
{
    $bundle = Product::factory()->bundle()->inCategory(Category::factory()->create())->create(array_merge(['base_price' => '1000.00', 'sales_mode' => SalesMode::Both], $attributes));
    app(BundleEditor::class)->save($bundle, $rows, $mode, $discount);

    return $bundle->refresh();
}

/** A cart with one line of the bundle per choice. */
function choiceCart(Product $bundle, array ...$choices): Cart
{
    $cart = Cart::factory()->create();

    foreach ($choices as $choice) {
        app(CartService::class)->add($cart, $bundle->refresh(), 1, null, $choice);
    }

    return $cart;
}
