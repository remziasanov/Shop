<?php

declare(strict_types=1);

use App\Enums\AttributeType;
use App\Filament\Widgets\AttributeMigrationWidget;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\Catalog\AttributeMigrationState;
use App\Services\Catalog\CatalogVersion;
use App\Services\Catalog\CategoryFilterService;
use App\Services\Catalog\StorefrontFilterSets;
use App\Settings\CatalogSettings;

/**
 * FL-04: «nothing to migrate» equals «migrated». The settings migration sets the flag at install/deploy time when no
 * product keeps characteristics only in JSON.
 */
function markMigrationFile(): object
{
    return require base_path('database/settings/2026_12_20_000700_mark_attributes_migrated_when_nothing_to_migrate.php');
}

/**
 * Runs the settings migration and reads the flag back from the repository (the migration writes it directly).
 */
function runMarkMigration(): ?string
{
    markMigrationFile()->up();

    return app(CatalogSettings::class)->refresh()->attributes_migrated_at;
}

it('is set by the migrations on a fresh database', function (): void {
    expect(app(CatalogSettings::class)->attributes_migrated_at)->not->toBeNull()
        ->and(app(AttributeMigrationState::class)->isMigrated())->toBeTrue();
});

it('settings migration sets the flag when no product is JSON-only', function (): void {
    attrNotMigrated();
    Product::factory()->create(['attributes' => []]);
    $v2 = Product::factory()->create(['attributes' => null]);
    $attribute = attrService()->createAttribute(['name' => 'Материал', 'type' => 'list']);
    attrService()->setProductValues($v2, [['attribute_id' => $attribute->id, 'values' => ['Дуб']]]);

    expect(runMarkMigration())->not->toBeNull();
});

it('settings migration keeps the flag null while a product holds v1 characteristics only in JSON', function (): void {
    attrNotMigrated();
    Product::factory()->create(['attributes' => [['name' => 'Вес', 'value' => '2 кг']]]);

    expect(runMarkMigration())->toBeNull();
});

it('settings migration keeps an already set value', function (): void {
    $settings = app(CatalogSettings::class);
    $settings->attributes_migrated_at = '2026-01-02T03:04:05+00:00';
    $settings->save();

    expect(runMarkMigration())->toBe('2026-01-02T03:04:05+00:00');
});

it('shows the first characteristic filter on the category page of a fresh shop without any migration step', function (): void {
    $this->withoutVite();
    // Deliberately no attrMigrated(): the flag comes from the settings migration.
    $category = Category::factory()->create(['slug' => 'mebel', 'name' => 'Мебель']);
    $product = Product::factory()->inCategory($category)->create(['attributes' => null, 'stock_qty' => 10]);
    $material = attrService()->createAttribute(['name' => 'Материал', 'type' => AttributeType::List, 'is_filterable' => true]);
    attrService()->setProductValues($product, [['attribute_id' => $material->id, 'values' => ['Дуб']]]);
    app(CategoryFilterService::class)->replaceSet($category, [['attribute_id' => $material->id]]);
    CatalogVersion::bump();

    expect(app(StorefrontFilterSets::class)->for($category->id)->rows)->toHaveCount(1);

    $this->get(route('catalog.category', $category->slug))->assertOk()->assertSee('Материал')->assertSee('Дуб');
});

it('keeps warning in the doctor and on the dashboard while the flag is null, even with nothing JSON-only', function (): void {
    attrNotMigrated();
    $this->actingAs(User::factory()->admin()->create());

    expect(app(AttributeMigrationState::class)->isPending())->toBeFalse()
        ->and(AttributeMigrationWidget::canView())->toBeTrue();

    attrMigrated();

    expect(AttributeMigrationWidget::canView())->toBeFalse();
});
