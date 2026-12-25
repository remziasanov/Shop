<?php

declare(strict_types=1);

use App\Enums\CheckStatus;
use App\Models\OrderItemComponent;
use App\Services\Orders\OrderService;
use App\Services\System\CheckResult;
use App\Services\System\EnvironmentChecker;
use App\Settings\CatalogSettings;
use Illuminate\Support\Facades\DB;

/*
 * NF-142: the invariants of bundles in `shop:doctor`.
 */

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'min_order_amount' => 0]);
});

function bundleCheck(): CheckResult
{
    return collect(app(EnvironmentChecker::class)->run())->firstWhere('key', 'bundles');
}

it('is quiet without bundles and with consistent ones (NF-142)', function (): void {
    expect(bundleCheck()->status)->toBe(CheckStatus::Ok);

    ['bundle' => $bundle] = coffeeSet();
    app(OrderService::class)->createFromCart(cartWith($bundle), checkoutData());

    expect(bundleCheck()->status)->toBe(CheckStatus::Ok)->and(bundleCheck()->value)->toBe('расхождений нет');
});

it('reports a broken snapshot, a stale cache and a lost mark (NF-142, BN-14)', function (): void {
    ['bundle' => $bundle] = coffeeSet();
    $order = app(OrderService::class)->createFromCart(cartWith($bundle), checkoutData());
    $component = OrderItemComponent::query()->first();
    $component->forceFill(['amount' => '1.00', 'returned_qty' => 99])->save();
    DB::table('products')->where('id', $bundle->id)->update(['stock_qty' => 77]);
    app(CatalogSettings::class)->getRepository()->updatePropertiesPayload('catalog', ['bundles_used_at' => null]);
    app(CatalogSettings::class)->refresh();

    $check = bundleCheck();

    expect($check->status)->toBe(CheckStatus::Warning)
        ->and($check->value)->toContain('нет отметки', 'доли состава', 'количества состава', (string) $order->number);

    bundlesOn();
    app(CatalogSettings::class)->getRepository()->updatePropertiesPayload('catalog', ['bundles_used_at' => now()->toIso8601String()]);
    app(CatalogSettings::class)->refresh();

    expect(bundleCheck()->value)->toContain('кэш остатка', 'NABOR-KOFE');

    OrderItemComponent::query()->delete();

    expect(bundleCheck()->value)->toContain('нет состава');
});
