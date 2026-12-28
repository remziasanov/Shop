<?php

declare(strict_types=1);

use App\Enums\BundleIssue;
use App\Enums\DiscountRuleType;
use App\Enums\OrderStatus;
use App\Enums\ProductKind;
use App\Models\BundleItem;
use App\Models\DiscountRule;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Services\Demo\DemoBundleSeeder;
use App\Services\System\EnvironmentChecker;
use App\Settings\CatalogSettings;
use App\Settings\DiscountSettings;
use Illuminate\Support\Facades\Storage;

/*
 * NF-146: the demo data of version 3.5.
 */

it('creates two bundles, a rule and a completed order once, with every switch off, and removes them (NF-146)', function (): void {
    Storage::fake('public');
    User::factory()->admin()->create();
    $this->artisan('shop:demo', ['--no-images' => true, '--force' => true])->assertSuccessful();
    $this->artisan('shop:demo', ['--no-images' => true, '--force' => true])->assertSuccessful();

    $settings = app(CatalogSettings::class)->refresh();
    $bundles = Product::query()->where('kind', ProductKind::Bundle->value)->orderBy('sku')->get();
    $order = Order::query()->where('customer_email', 'demo-order-41@example.com')->sole();

    $choice = $bundles->firstWhere('sku', DemoBundleSeeder::CHOICE_SKU);

    expect($bundles->pluck('sku')->all())->toBe([DemoBundleSeeder::CHOICE_SKU, DemoBundleSeeder::PACK_SKU, DemoBundleSeeder::SET_SKU])
        ->and(BundleItem::query()->count())->toBe(6)
        // 3.6.1: a set with a choosable row, stored with the switch off and not for sale until it is turned on.
        ->and([$choice->bundle_has_choice, $choice->bundle_issue, $settings->bundle_choice_enabled])->toBe([true, BundleIssue::ChoiceOff, false])
        ->and(DiscountRule::query()->where('type', DiscountRuleType::Together->value)->where('is_active', false)->count())->toBe(1)
        ->and($order->status)->toBe(OrderStatus::Completed)
        ->and(OrderItem::query()->where('order_id', $order->id)->sole()->components()->count())->toBe(3)
        ->and([$settings->bundles_enabled, $settings->together_enabled, $settings->bundle_show_on_parts, app(DiscountSettings::class)->enabled])->toBe([false, false, false, false])
        ->and(collect(app(EnvironmentChecker::class)->run())->firstWhere('key', 'bundles')->value)->toBe('расхождений нет');

    $this->artisan('shop:demo', ['--no-images' => true, '--force' => true, '--fresh' => true])->assertSuccessful();

    expect(Product::query()->where('kind', ProductKind::Bundle->value)->count())->toBe(3)
        ->and(Order::query()->where('customer_email', 'demo-order-41@example.com')->count())->toBe(1);
});
