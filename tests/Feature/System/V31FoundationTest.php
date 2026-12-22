<?php

declare(strict_types=1);

use App\Enums\CustomerTelegramEvent;
use App\Enums\ProductRelationType;
use App\Enums\StockSubscriptionChannel;
use App\Enums\TelegramMessageKind;
use App\Filament\Pages\Settings\ManageCatalogSettings;
use App\Filament\Pages\Settings\ManageTelegramSettings;
use App\Models\Product;
use App\Models\ProductRelation;
use App\Models\ProductVariant;
use App\Models\Role;
use App\Models\SearchMiss;
use App\Models\SearchSynonym;
use App\Models\StockSubscription;
use App\Models\User;
use App\Services\Telegram\CustomerTelegramPreferences;
use App\Services\Users\PermissionRegistry;
use App\Settings\CatalogSettings;
use App\Settings\TelegramSettings;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

/**
 * Version 3.1 foundation (TZ section 35): tables, models, settings, rights (NF-65, NF-68, NF-72).
 */
const V31_PERMISSIONS = [
    'stock_subscriptions.view', 'stock_subscriptions.delete',
    'search_synonyms.view', 'search_synonyms.create', 'search_synonyms.update', 'search_synonyms.delete',
    'search_misses.view', 'search_misses.delete',
];

it('has the columns of section 35', function (string $table, array $columns): void {
    expect(Schema::hasColumns($table, $columns))->toBeTrue();
})->with([
    ['wishlist_items', ['customer_id', 'product_id', 'created_at']],
    ['stock_subscriptions', ['product_id', 'variant_id', 'variant_key', 'customer_id', 'telegram_account_id', 'channel', 'email', 'recipient_key', 'consent_at', 'consent_ip', 'notified_at', 'expires_at', 'failed_at', 'created_at', 'updated_at']],
    ['product_relations', ['product_id', 'related_product_id', 'type', 'sort_order']],
    ['search_synonyms', ['words', 'is_active', 'created_at', 'updated_at']],
    ['search_misses', ['query', 'hits', 'last_seen_at', 'created_at']],
]);

it('keeps one subscription per card or variant and recipient (BS-04)', function (): void {
    $product = Product::factory()->create();
    $variant = ProductVariant::factory()->create(['product_id' => $product->id]);
    $attributes = ['product_id' => $product->id, 'email' => 'same@example.com'];

    $card = StockSubscription::factory()->create($attributes);
    StockSubscription::factory()->create($attributes + ['variant_id' => $variant->id]);

    expect($card->variant_key)->toBe(0)
        ->and($card->channel)->toBe(StockSubscriptionChannel::Email)
        ->and($card->recipient_key)->toBe('e:'.hash('sha256', 'same@example.com'))
        ->and(StockSubscription::factory()->telegram()->create()->recipient_key)->toStartWith('t:')
        ->and($product->stockSubscriptions()->count())->toBe(2)
        ->and($variant->stockSubscriptions()->count())->toBe(1)
        ->and(fn () => StockSubscription::factory()->create($attributes))->toThrow(UniqueConstraintViolationException::class);
});

it('stores links, synonyms and misses through their models', function (): void {
    $product = Product::factory()->create();
    $link = ProductRelation::factory()->create(['product_id' => $product->id, 'type' => ProductRelationType::BoughtTogether]);
    $synonym = SearchSynonym::factory()->create(['words' => ['толстовка', 'худи']]);
    $miss = SearchMiss::factory()->create();

    expect($product->productRelations()->first()?->is($link))->toBeTrue()
        ->and($link->type->label())->toBe('С этим покупают')
        ->and($synonym->refresh()->words)->toBe(['толстовка', 'худи'])
        ->and($miss->refresh()->hits)->toBe(1);
});

it('gives the settings their defaults and shows every switch (NF-68, BS-11)', function (): void {
    $settings = app(CatalogSettings::class);

    expect([$settings->wishlist_enabled, $settings->bought_together_enabled, $settings->auto_similar_enabled, $settings->recently_viewed_enabled, $settings->cart_related_enabled, $settings->search_layout_fix_enabled, $settings->stock_subscriptions_enabled])
        ->each->toBeTrue()
        ->and([$settings->stock_subscription_threshold, $settings->stock_subscription_ttl_days, $settings->stock_subscription_run_limit])->toBe([1, 180, 100]);

    $this->actingAs(User::factory()->admin()->create());

    // Every switch of version 3.1 is shown.
    $page = Livewire::test(ManageCatalogSettings::class)->assertFormFieldIsVisible('wishlist_enabled');

    foreach (['bought_together_enabled', 'auto_similar_enabled', 'recently_viewed_enabled', 'cart_related_enabled', 'search_layout_fix_enabled'] as $field) {
        $page->assertFormFieldIsVisible($field);
    }

    foreach (['stock_subscriptions_enabled', 'stock_subscription_threshold', 'stock_subscription_ttl_days', 'stock_subscription_run_limit'] as $field) {
        $page->assertFormFieldIsVisible($field);
    }

    // BS-11: the bounds of the three numbers.
    foreach (['stock_subscription_threshold' => [0, 1001], 'stock_subscription_ttl_days' => [29, 366], 'stock_subscription_run_limit' => [9, 501]] as $field => $values) {
        foreach ($values as $value) {
            Livewire::test(ManageCatalogSettings::class)->fillForm([$field => $value])->call('save')->assertHasFormErrors([$field]);
        }
    }

    $page->fillForm(['wishlist_enabled' => false])->call('save')->assertHasNoFormErrors();

    app()->forgetInstance(CatalogSettings::class);
    $saved = app(CatalogSettings::class);
    expect($saved->wishlist_enabled)->toBeFalse()
        ->and($saved->bought_together_enabled)->toBeTrue()
        ->and($saved->search_layout_fix_enabled)->toBeTrue()
        ->and($saved->stock_subscriptions_enabled)->toBeTrue()
        ->and($saved->stock_subscription_run_limit)->toBe(100);
});

it('has the «back in stock» Telegram event, on by default (BS-03)', function (): void {
    expect(app(TelegramSettings::class)->notify_back_in_stock)->toBeTrue()
        ->and(CustomerTelegramEvent::BackInStock->kind())->toBe(TelegramMessageKind::BackInStock)
        ->and(CustomerTelegramEvent::BackInStock->label())->toBe('Товар снова в наличии')
        ->and(CustomerTelegramEvent::BackInStock->customerLabel())->toBe('Товар снова в наличии');
});

it('shows the «back in stock» switch to the shop and the customer (TN-02, TN-05)', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(ManageTelegramSettings::class)
        ->assertFormFieldIsVisible('notify_back_in_stock')
        ->call('save')
        ->assertHasNoFormErrors();

    app()->forgetInstance(TelegramSettings::class);
    expect(app(TelegramSettings::class)->notify_back_in_stock)->toBeTrue()
        ->and(app(CustomerTelegramPreferences::class)->switchable())->toContain(CustomerTelegramEvent::BackInStock);
});

it('grants the new rights to the system «Менеджер» only, keeping what the owner changed (NF-65)', function (): void {
    expect(PermissionRegistry::managerDefaults())->toContain(...V31_PERMISSIONS);

    $migration = require database_path('migrations/2026_12_22_100006_grant_manager_v31_permissions.php');
    $manager = Role::query()->where('code', 'manager')->firstOrFail();
    $custom = Role::factory()->create(['code' => 'content']);
    expect($manager->storedPermissions())->toContain(...V31_PERMISSIONS);

    $migration->down();
    expect($manager->refresh()->storedPermissions())->not->toContain(...V31_PERMISSIONS);

    // The owner took a right away from the role: it stays away.
    DB::table('role_permissions')->where('role_id', $manager->id)->where('permission', 'products.delete')->delete();
    $version = $manager->refresh()->permissions_version;

    $migration->up();
    $migration->up();

    expect($manager->refresh()->storedPermissions())->toContain(...V31_PERMISSIONS)->not->toContain('products.delete')
        ->and($manager->permissions_version)->toBe($version + 1)
        ->and($custom->refresh()->storedPermissions())->toBe([]);
});
