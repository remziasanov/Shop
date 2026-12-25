<?php

declare(strict_types=1);

use App\Enums\BundlePriceMode;
use App\Enums\SalesMode;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Bundles\BundleEditor;
use App\Settings\CatalogSettings;

/**
 * Switches bundles on (the admin switch stays locked in part 1 of stage 33).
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
