<?php

declare(strict_types=1);

use App\Filament\Resources\Products\Pages\ListProducts;
use App\Jobs\RecalculatePrices;
use App\Models\Product;
use App\Models\User;
use App\Services\Bundles\BundleAggregator;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * BN-14: the caches follow on every path that changes a component.
 */

beforeEach(function (): void {
    sales(['stock_tracking' => true]);
});

it('is one collector per request, so a step refreshes its bundles together', function (): void {
    expect(app(BundleAggregator::class))->toBe(app(BundleAggregator::class));
});

it('follows a recalculation run by the queue worker', function (): void {
    ['bundle' => $bundle, 'coffee' => $coffee] = coffeeSet();
    DB::table('products')->where('id', $coffee->id)->update(['base_price' => '700.00']);
    config(['queue.default' => 'database']);

    RecalculatePrices::dispatch([$coffee->id]);
    // A test process is large: the worker's own memory limit must not stop it.
    $this->artisan('queue:work', ['--stop-when-empty' => true, '--memory' => 4096])->assertSuccessful();

    expect($bundle->refresh()->base_price)->toBe('2583.00');
});

it('follows a bulk action that writes without model events', function (): void {
    ['bundle' => $bundle, 'spoon' => $spoon] = coffeeSet();
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(ListProducts::class)->callTableBulkAction('deactivate', [$spoon->id]);

    expect($bundle->refresh()->stock_qty)->toBe(0)->and($bundle->bundle_issue?->value)->toBe('component_inactive');
});

it('runs one refresh for many components changed in one transaction', function (): void {
    ['turka' => $turka, 'coffee' => $coffee, 'spoon' => $spoon] = coffeeSet();
    $queries = 0;
    DB::listen(function ($query) use (&$queries): void {
        $queries += str_contains($query->sql, 'bundle_items') ? 1 : 0;
    });

    DB::transaction(function () use ($turka, $coffee, $spoon): void {
        foreach (Product::query()->findMany([$turka->id, $coffee->id, $spoon->id]) as $product) {
            $product->update(['base_price' => '10.00']);
        }
    });

    // One search for the bundles of the changed components and one read of their rows.
    expect($queries)->toBe(2);
});
