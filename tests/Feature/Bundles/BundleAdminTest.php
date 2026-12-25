<?php

declare(strict_types=1);

use App\Enums\BundlePriceMode;
use App\Filament\Pages\Settings\ManageCatalogSettings;
use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\Catalog\CatalogVersion;
use App\Services\Warehouse\UnitSearch;
use App\Settings\CatalogSettings;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->actingAs(User::factory()->admin()->create());
});

it('offers no bundle anywhere while they are off (NF-138)', function (): void {
    Livewire::test(ListProducts::class)->assertActionHidden('createBundle');
    $product = sellable();

    Livewire::test(EditProduct::class, ['record' => $product->id])
        ->assertDontSee(__('bundles.admin.tab'))
        ->assertFormFieldIsHidden('bundle_price_mode');

    // The address of «Создать комплект» alone does not make one.
    Livewire::withQueryParams(['kind' => 'bundle'])->test(CreateProduct::class)->assertFormFieldIsHidden('bundle_price_mode');
});

it('turns the switch on from the settings page and drops the storefront caches (BN-01)', function (): void {
    $version = CatalogVersion::current();

    Livewire::test(ManageCatalogSettings::class)
        ->assertFormFieldIsEnabled('bundles_enabled')
        ->set('data.bundles_enabled', true)
        ->call('save')
        ->assertHasNoFormErrors();

    expect(app(CatalogSettings::class)->refresh()->bundles_enabled)->toBeTrue()
        ->and(CatalogVersion::current())->not->toBe($version);
});

it('creates a bundle with its composition and shows what it gives (BN-47, BN-48)', function (): void {
    bundlesOn();
    $turka = sellable(['name' => 'Турка', 'sku' => 'TURKA', 'base_price' => '1290.00', 'stock_qty' => 5]);
    $coffee = sellable(['name' => 'Кофе', 'sku' => 'COFFEE', 'base_price' => '640.00', 'stock_qty' => 7]);

    Livewire::withQueryParams(['kind' => 'bundle'])->test(CreateProduct::class)
        ->fillForm(['name' => 'Набор', 'sku' => 'NABOR', 'category_id' => Category::factory()->create()->id, 'unit' => 'шт'])
        ->set('data.bundle_rows', ['a' => ['unit' => 'p:'.$turka->id, 'qty' => 1], 'b' => ['unit' => 'p:'.$coffee->id, 'qty' => 2]])
        ->fillForm(['bundle_price_mode' => BundlePriceMode::Percent->value, 'bundle_discount' => '10'])
        ->assertSee(__('bundles.admin.can_assemble', ['qty' => 3]))
        ->call('create')
        ->assertHasNoFormErrors();

    $bundle = Product::query()->where('sku', 'NABOR')->sole();

    expect($bundle->isBundle())->toBeTrue()
        ->and($bundle->final_price)->toBe('2313.00')
        ->and($bundle->stock_qty)->toBe(3)
        ->and($bundle->bundleItems()->pluck('qty')->all())->toBe([1, 2]);

    // A save that does not touch the composition keeps the version.
    Livewire::test(EditProduct::class, ['record' => $bundle->id])->fillForm(['name' => 'Набор 2'])->call('save')->assertHasNoFormErrors();
    expect($bundle->refresh()->bundle_version)->toBe(1)->and($bundle->name)->toBe('Набор 2');

    Livewire::test(EditProduct::class, ['record' => $bundle->id])
        ->set('data.bundle_rows', ['a' => ['unit' => 'p:'.$turka->id, 'qty' => 2]])
        ->call('save')
        ->assertHasNoFormErrors();
    expect($bundle->refresh()->bundle_version)->toBe(2)->and($bundle->final_price)->toBe('2322.00');
});

it('shows a composition error at its row and saves nothing (BN-04)', function (): void {
    bundlesOn();
    $spoon = sellable(['base_price' => '180.00']);

    Livewire::withQueryParams(['kind' => 'bundle'])->test(CreateProduct::class)
        ->fillForm(['name' => 'Набор', 'sku' => 'NABOR', 'category_id' => Category::factory()->create()->id])
        ->set('data.bundle_rows', ['a' => ['unit' => 'p:'.$spoon->id, 'qty' => 1], 'b' => ['unit' => 'p:'.$spoon->id, 'qty' => 1]])
        ->call('create')
        ->assertHasFormErrors(['bundle_rows.b.unit']);

    expect(Product::query()->where('sku', 'NABOR')->exists())->toBeFalse();
});

it('searches only possible components (BN-04, BN-47)', function (): void {
    ['bundle' => $bundle] = coffeeSet();
    sellable(['name' => 'Кофе по запросу', 'price_on_request' => true]);

    expect(array_values(app(UnitSearch::class)->search('Кофе', forBundle: true)))->toBe(['COFFEE — Кофе 250 г'])
        ->and(app(UnitSearch::class)->search('Набор'))->toBe([]);
});

it('lists bundles with their state (BN-49)', function (): void {
    ['bundle' => $bundle, 'spoon' => $spoon] = coffeeSet();
    $spoon->update(['is_active' => false]);

    Livewire::test(ListProducts::class)
        ->assertActionVisible('createBundle')
        ->assertSee(__('bundles.issues.component_inactive'))
        ->filterTable('bundle_attention')
        ->assertCanSeeTableRecords([$bundle->refresh()])
        ->assertCanNotSeeTableRecords([$spoon]);
});
