<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/attributes.php';

use App\Filament\Resources\Products\Pages\ListProducts;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\Catalog\AttributeMigrationState;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

/**
 * FL-04: «pending» means some product has characteristics only in JSON; in v2 the JSON is a cache of the tables.
 */
function v2ProductWithCharacteristic(): Product
{
    $product = Product::factory()->create(['category_id' => Category::factory()->create()->id, 'attributes' => null]);
    $attribute = attrService()->createAttribute(['name' => 'Материал', 'type' => 'list', 'is_filterable' => true]);
    attrService()->setProductValues($product, [['attribute_id' => $attribute->id, 'values' => ['Дуб']]]);

    return $product;
}

it('is not pending on a fresh shop after the first v2 characteristic is set', function (): void {
    attrNotMigrated();
    $state = app(AttributeMigrationState::class);
    expect($state->isPending())->toBeFalse();

    $product = v2ProductWithCharacteristic();

    // The JSON cache of the product is filled from the tables, yet nothing is JSON-only.
    expect(Product::query()->whereKey($product->id)->value('attributes'))->not->toBeNull()
        ->and($state->isMigrated())->toBeFalse()
        ->and($state->isPending())->toBeFalse();
});

it('is pending while a product has v1 characteristics only in JSON', function (): void {
    attrNotMigrated();
    v2ProductWithCharacteristic();
    expect(app(AttributeMigrationState::class)->isPending())->toBeFalse();

    Product::factory()->create(['attributes' => [['name' => 'Вес', 'value' => '2 кг']]]);

    expect(app(AttributeMigrationState::class)->isPending())->toBeTrue();
});

it('is not pending when the JSON is empty or the flag is set', function (): void {
    attrNotMigrated();
    Product::factory()->create(['attributes' => []]);
    $state = app(AttributeMigrationState::class);
    expect($state->isPending())->toBeFalse();

    Product::factory()->create(['attributes' => [['name' => 'Вес', 'value' => '2 кг']]]);
    expect($state->isPending())->toBeTrue();

    attrMigrated();
    expect(app(AttributeMigrationState::class)->isPending())->toBeFalse();
});

it('keeps the bulk characteristic actions enabled on a v2 shop', function (): void {
    actingAs(User::factory()->admin()->create());
    v2ProductWithCharacteristic();

    Livewire::test(ListProducts::class)
        ->assertActionEnabled(TestAction::make('set_attribute')->table()->bulk())
        ->assertActionEnabled(TestAction::make('remove_attribute')->table()->bulk());
});

it('scans for JSON-only products once per render of the product list (R5)', function (): void {
    attrNotMigrated();
    actingAs(User::factory()->admin()->create());
    Product::factory()->withJsonSpecs()->create();

    $scans = 0;
    DB::listen(function ($query) use (&$scans): void {
        if (str_contains($query->sql, 'product_attribute_values') && str_contains(strtolower($query->sql), 'not exists')) {
            $scans++;
        }
    });

    Livewire::test(ListProducts::class)->assertSuccessful();

    // Set and remove bulk actions each ask for `disabled` and `tooltip`: four calls, one scan.
    expect($scans)->toBe(1);
});

it('drops the memo when a product is written or the migration finishes', function (): void {
    attrNotMigrated();
    $state = app(AttributeMigrationState::class);

    expect($state->isPending())->toBeFalse();

    Product::factory()->withJsonSpecs()->create();
    expect($state->isPending())->toBeTrue();

    $state->finish();
    expect($state->isPending())->toBeFalse();

    attrNotMigrated();
    expect($state->isPending())->toBeTrue();

    DB::table('products')->update(['attributes' => null]);
    $state->forgetPending();
    expect($state->isPending())->toBeFalse();
});

it('is one instance per request', function (): void {
    expect(app(AttributeMigrationState::class))->toBe(app(AttributeMigrationState::class));

    app()->forgetScopedInstances();

    expect(app(AttributeMigrationState::class))->toBeInstanceOf(AttributeMigrationState::class);
});
