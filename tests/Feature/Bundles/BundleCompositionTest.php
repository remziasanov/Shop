<?php

declare(strict_types=1);

use App\Enums\AgeRestriction;
use App\Enums\AuditAction;
use App\Enums\BundleIssue;
use App\Enums\BundlePriceMode;
use App\Enums\PriceChangeSource;
use App\Enums\PriceRuleAction;
use App\Enums\PriceRuleScope;
use App\Exceptions\BundleException;
use App\Exceptions\StockOperationException;
use App\Exceptions\VariantException;
use App\Models\AdminAuditEntry;
use App\Models\BundleItem;
use App\Models\Category;
use App\Models\PriceHistory;
use App\Models\PriceRule;
use App\Models\Product;
use App\Services\Bundles\BundleAvailability;
use App\Services\Bundles\BundleEditor;
use App\Services\Bundles\BundleQuote;
use App\Services\Bundles\BundleReconciler;
use App\Services\Catalog\ProductDuplicator;
use App\Services\Pricing\PriceRuleRepository;
use App\Services\Pricing\ProductPriceUpdater;
use App\Services\Stock\StockContext;
use App\Services\Stock\StockQuantity;
use App\Services\Stock\StockService;
use App\Services\Variants\VariantService;
use App\Settings\CatalogSettings;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
});

function quoteOf(Product $bundle): BundleQuote
{
    return app(BundleAvailability::class)->quote([$bundle->id])[$bundle->id];
}

it('calculates the price and the availability of a new bundle (BN-11, BN-18)', function (): void {
    ['bundle' => $bundle] = coffeeSet();

    expect($bundle->base_price)->toBe('2475.00')
        ->and($bundle->final_price)->toBe('2475.00')
        ->and($bundle->bundle_parts_price)->toBe('2750.00')
        ->and($bundle->stock_qty)->toBe(3)
        ->and($bundle->reserved_qty)->toBe(0)
        ->and($bundle->bundle_version)->toBe(1)
        ->and(app(CatalogSettings::class)->bundles_used_at)->not->toBeNull()
        ->and(quoteOf($bundle)->limiting?->product?->sku)->toBe('COFFEE')
        ->and(AdminAuditEntry::query()->where('action', AuditAction::BundleCompositionChanged->value)->count())->toBe(1);
});

it('refuses what cannot be a component (BN-02…BN-04)', function (): void {
    ['bundle' => $bundle, 'turka' => $turka, 'spoon' => $spoon] = coffeeSet();
    $colour = optionWith('Цвет', ['красный']);
    $card = variantCard([], $colour);
    variantOf($card, [$colour->values[0]]);
    $onRequest = sellable(['price_on_request' => true]);
    $other = makeBundle([[$spoon, 2]]);
    $editor = app(BundleEditor::class);
    $rows = fn (string ...$units): array => array_map(fn (string $unit): array => ['unit' => $unit, 'qty' => 1], $units);

    foreach ([
        $rows('p:'.$other->id, 'p:'.$spoon->id), $rows('p:'.$bundle->id, 'p:'.$spoon->id), $rows('p:'.$card->id, 'p:'.$spoon->id),
        $rows('p:'.$onRequest->id, 'p:'.$spoon->id), $rows('p:'.$turka->id, 'p:'.$turka->id), $rows('p:'.$turka->id), [], [['unit' => 'p:'.$turka->id, 'qty' => 100]],
        $rows(...array_map(fn (): string => 'p:'.sellable()->id, range(1, 11))),
    ] as $bad) {
        expect(fn () => $editor->save($bundle, $bad, BundlePriceMode::Percent, '0'))->toThrow(BundleException::class);
    }

    expect(fn () => $editor->save($turka, $rows('p:'.$spoon->id, 'p:'.$turka->id), BundlePriceMode::Percent, '0'))->toThrow(BundleException::class)
        ->and(fn () => $editor->save($bundle, $rows('p:'.$spoon->id, 'p:'.$turka->id), BundlePriceMode::Percent, '100'))->toThrow(BundleException::class)
        ->and(fn () => $editor->save($bundle, $rows('p:'.$spoon->id, 'p:'.$turka->id), BundlePriceMode::Amount, '999999'))->toThrow(BundleException::class)
        ->and($bundle->refresh()->bundle_version)->toBe(1)
        ->and(BundleItem::query()->where('bundle_id', $bundle->id)->count())->toBe(3);
});

it('never changes the type and gives a bundle no variants and no stock (BN-02, BN-10)', function (): void {
    ['bundle' => $bundle, 'spoon' => $spoon] = coffeeSet();
    $stock = app(StockService::class);

    expect(fn () => $spoon->forceFill(['kind' => 'bundle'])->save())->toThrow(BundleException::class)
        ->and(fn () => $bundle->forceFill(['price_on_request' => true])->save())->toThrow(BundleException::class)
        ->and(fn () => app(VariantService::class)->enable($bundle->refresh(), [optionWith('Размер', ['S'])->id]))->toThrow(VariantException::class)
        ->and(fn () => $stock->setStock($bundle->refresh(), 5))->toThrow(LogicException::class)
        ->and(fn () => $stock->adjust($bundle->refresh(), 1))->toThrow(StockOperationException::class)
        ->and($stock->receive([new StockQuantity($bundle->id, null, 5)])[0]->applied)->toBe(0)
        ->and($bundle->refresh()->stock_qty)->toBe(3)
        ->and(DB::table('stock_movements')->where('product_id', $bundle->id)->count())->toBe(0);
});

it('keeps a component from being lost (BN-07)', function (): void {
    ['bundle' => $bundle, 'spoon' => $spoon] = coffeeSet();

    expect(fn () => $spoon->forceDelete())->toThrow(BundleException::class)
        ->and(fn () => app(VariantService::class)->enable($spoon, [optionWith('Размер', ['S'])->id]))->toThrow(VariantException::class);

    $spoon->delete();

    expect($bundle->refresh()->bundle_issue)->toBe(BundleIssue::ComponentDeleted)
        ->and($bundle->stock_qty)->toBe(0)
        // The last price stays while a part is missing.
        ->and($bundle->base_price)->toBe('2475.00');

    $spoon->restore();

    expect($bundle->refresh()->bundle_issue)->toBeNull()->and($bundle->stock_qty)->toBe(3);
});

it('names the reason of an unavailable bundle and recovers (BN-06)', function (Closure $break, BundleIssue $issue): void {
    ['bundle' => $bundle, 'spoon' => $spoon] = coffeeSet();
    $break($spoon);

    expect(quoteOf($bundle)->issue)->toBe($issue)
        ->and(quoteOf($bundle)->qty)->toBe(0)
        ->and($bundle->refresh()->bundle_issue)->toBe($issue);
})->with([
    'switched off' => [fn (Product $p) => $p->update(['is_active' => false]), BundleIssue::ComponentInactive],
    'price on request' => [fn (Product $p) => $p->update(['price_on_request' => true]), BundleIssue::ComponentRequest],
    'stricter age' => [fn (Product $p) => $p->update(['age_restriction' => AgeRestriction::Age18]), BundleIssue::Age],
]);

it('asks for an age limit at least as strict as the components have (BN-08)', function (): void {
    bundlesOn();
    $wine = sellable(['age_restriction' => AgeRestriction::Age18]);

    expect(fn () => makeBundle([[$wine, 2]]))->toThrow(BundleException::class)
        ->and(makeBundle([[$wine, 2]], attributes: ['age_restriction' => AgeRestriction::Age18])->bundle_issue)->toBeNull();
});

it('counts reserved and untracked components (BN-11)', function (): void {
    ['bundle' => $bundle, 'turka' => $turka, 'coffee' => $coffee] = coffeeSet();
    app(StockService::class)->setStock($coffee, null);

    expect(quoteOf($bundle)->qty)->toBe(5)->and($bundle->refresh()->stock_qty)->toBe(5);

    DB::table('products')->where('id', $turka->id)->update(['reserved_qty' => 4]);

    expect(quoteOf($bundle)->qty)->toBe(1);

    sales(['stock_tracking' => false]);
    app()->forgetInstance(BundleAvailability::class);

    expect(quoteOf($bundle)->qty)->toBeNull();
});

it('keeps the cache up to date after the commit, also from nested transactions (BN-13, D-327)', function (): void {
    ['bundle' => $bundle, 'coffee' => $coffee] = coffeeSet();
    $stock = app(StockService::class);

    DB::transaction(function () use ($stock, $coffee, $bundle): void {
        DB::transaction(fn () => $stock->adjust($coffee, -5));

        // Nothing is written while a transaction is open.
        expect($bundle->refresh()->stock_qty)->toBe(3);
    });

    expect($bundle->refresh()->stock_qty)->toBe(1);

    $stock->receive([new StockQuantity($coffee->id, null, 10)], StockContext::customer());
    expect($bundle->refresh()->stock_qty)->toBe(5);
});

it('leaves no trace of a rolled back change and recomputes with the next one', function (): void {
    ['bundle' => $bundle, 'coffee' => $coffee, 'spoon' => $spoon] = coffeeSet();
    $stock = app(StockService::class);

    try {
        DB::transaction(function () use ($stock, $coffee): void {
            $stock->adjust($coffee, -7);

            throw new RuntimeException('rollback');
        });
    } catch (RuntimeException) {
    }

    expect($bundle->refresh()->stock_qty)->toBe(3);
    $stock->adjust($spoon, -1);
    expect($bundle->refresh()->stock_qty)->toBe(3);
});

it('reconciles with shop:bundles (BN-14, NF-140)', function (): void {
    ['bundle' => $bundle] = coffeeSet();
    DB::table('products')->where('id', $bundle->id)->update(['stock_qty' => 99, 'base_price' => '1.00']);

    $this->artisan('shop:bundles')->assertSuccessful();

    expect($bundle->refresh()->stock_qty)->toBe(3)
        ->and($bundle->base_price)->toBe('2475.00')
        ->and(app(BundleReconciler::class)->run())->toBe(['enabled' => true, 'checked' => 1, 'changed' => 0]);

    bundlesOn(['bundles_enabled' => false]);
    DB::enableQueryLog();
    DB::flushQueryLog();
    $this->artisan('shop:bundles')->assertSuccessful();

    expect(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => ! str_contains($sql, '"settings"') && ! str_contains($sql, '`settings`')))->toBe([]);
});

it('follows the price of a component and ignores price rules (BN-17…BN-19)', function (): void {
    ['bundle' => $bundle, 'coffee' => $coffee] = coffeeSet();

    $coffee->update(['base_price' => '700.00']);

    expect($bundle->refresh()->base_price)->toBe('2583.00')
        ->and($bundle->bundle_parts_price)->toBe('2870.00')
        ->and(PriceHistory::query()->where('product_id', $bundle->id)->latest('id')->first()?->source)->toBe(PriceChangeSource::Bundle);

    $coffee->update(['base_price' => '640.00']);
    PriceRule::factory()->create(['action' => PriceRuleAction::DiscountPercent, 'value' => '50.00', 'scope' => PriceRuleScope::All, 'is_active' => true]);
    app(PriceRuleRepository::class)->flush();
    app(ProductPriceUpdater::class)->recalculate(Product::query()->pluck('id'));

    // The rule halves the components; the bundle is −10 % of their new sum, not halved twice.
    app(BundleReconciler::class)->run();

    expect($bundle->refresh()->final_price)->toBe($bundle->base_price)->and($bundle->base_price)->toBe('1237.50');
});

it('supports a fixed price and an amount off (BN-17)', function (): void {
    bundlesOn();
    $spoon = sellable(['base_price' => '180.00']);
    $fixed = makeBundle([[$spoon, 6]], BundlePriceMode::Fixed, null, ['base_price' => '900.00']);
    $amount = makeBundle([[$spoon, 6]], BundlePriceMode::Amount, '80');

    expect($fixed->final_price)->toBe('900.00')->and($fixed->bundle_parts_price)->toBe('1080.00')
        ->and($amount->final_price)->toBe('1000.00');
});

it('copies a bundle with its composition (BN-50)', function (): void {
    ['bundle' => $bundle] = coffeeSet();
    $copy = app(ProductDuplicator::class)->duplicate($bundle)->refresh();

    expect($copy->isBundle())->toBeTrue()
        ->and($copy->is_active)->toBeFalse()
        ->and($copy->bundleItems()->count())->toBe(3)
        ->and($copy->final_price)->toBe('2475.00')
        ->and($copy->stock_qty)->toBe(3);
});

it('makes no query for bundles while none exists (NF-138)', function (): void {
    bundlesOn();
    $product = sellable();
    DB::enableQueryLog();
    DB::flushQueryLog();
    app(StockService::class)->adjust($product, 1);

    expect(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => str_contains($sql, 'bundle_items')))->toBe([]);
});

it('refuses the editor while bundles are off (BN-01)', function (): void {
    $spoon = sellable();
    $bundle = Product::factory()->bundle()->inCategory(Category::factory()->create())->create(['base_price' => '1.00']);

    expect(fn () => app(BundleEditor::class)->save($bundle, [['unit' => 'p:'.$spoon->id, 'qty' => 2]], BundlePriceMode::Percent, '0'))->toThrow(BundleException::class);
});
