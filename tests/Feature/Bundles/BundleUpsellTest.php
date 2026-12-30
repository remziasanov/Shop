<?php

declare(strict_types=1);

use App\Enums\BundlePriceMode;
use App\Enums\CategoryAccessMode;
use App\Models\Product;
use App\Services\Bundles\BundleUpsell;
use App\Settings\CatalogSettings;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/*
 * BN-26, NF-141: «Выгоднее в комплекте».
 */

beforeEach(function (): void {
    $this->withoutVite();
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
});

function upsellOn(bool $on = true): void
{
    $settings = app(CatalogSettings::class);
    $settings->bundle_show_on_parts = $on;
    $settings->save();
}

function productHtml(Product $product): string
{
    return (string) test()->get('/product/'.$product->refresh()->slug)->assertOk()->getContent();
}

function productQueries(Product $product): int
{
    test()->get('/product/'.$product->slug);
    DB::flushQueryLog();
    DB::enableQueryLog();
    test()->get('/product/'.$product->slug)->assertOk();
    DB::disableQueryLog();

    return count(DB::getQueryLog());
}

it('is off by default and shows up to three sellable bundles by benefit when on (BN-26)', function (): void {
    ['bundle' => $set, 'turka' => $turka, 'coffee' => $coffee] = coffeeSet();
    $more = makeBundle([[$turka, 1], [$coffee, 1]], discount: '30', attributes: ['name' => 'Выгодный']);
    $inactive = makeBundle([[$turka, 2]], attributes: ['name' => 'Выключенный']);
    $inactive->update(['is_active' => false]);
    makeBundle([[$turka, 3]], discount: '1', attributes: ['name' => 'Слабый']);
    makeBundle([[$turka, 4]], discount: '2', attributes: ['name' => 'Средний']);

    expect(productHtml($turka))->not->toContain('data-related="in-bundles"');

    upsellOn();
    $html = productHtml($turka);
    $block = substr($html, (int) strpos($html, 'data-related="in-bundles"'));
    $block = substr($block, 0, (int) strpos($block, '</section>'));

    expect($block)->toContain('Выгоднее в комплекте', 'Выгодный', 'Набор для кофе')->not->toContain('Выключенный', 'Слабый')
        ->and(strpos($block, 'Выгодный'))->toBeLessThan(strpos($block, 'Набор для кофе'));
});

it('adds at most two queries and none for a product without bundles beyond the lookup (NF-141)', function (): void {
    ['turka' => $turka] = coffeeSet();
    $plain = productQueries($turka);
    upsellOn();

    expect(productQueries($turka) - $plain)->toBeLessThanOrEqual(2);
});

it('follows the selected variant (BN-26)', function (): void {
    ['turka' => $turka] = coffeeSet();
    upsellOn();
    $colour = optionWith('Цвет', ['красный', 'синий']);
    $card = variantCard([], $colour);
    $red = variantOf($card, [$colour->values[0]], ['stock_qty' => 9]);
    $blue = variantOf($card, [$colour->values[1]], ['stock_qty' => 9]);
    makeBundle([[$red, 2]], attributes: ['name' => 'Красный набор']);

    $onRed = (string) $this->get('/product/'.$card->refresh()->slug.'?variant='.$red->id)->getContent();
    $onBlue = (string) $this->get('/product/'.$card->slug.'?variant='.$blue->id)->getContent();
    $hidden = fn (string $html): bool => str_contains(substr($html, (int) strpos($html, 'data-related="in-bundles"'), 600), 'display: none');

    expect($onRed)->toContain('Красный набор')
        ->and($hidden($onRed))->toBeFalse()
        ->and($hidden($onBlue))->toBeTrue();
});

it('has no block while bundles are off (BN-01)', function (): void {
    ['turka' => $turka] = coffeeSet();
    upsellOn();
    bundlesOn(['bundles_enabled' => false]);

    expect(productHtml($turka))->not->toContain('data-related="in-bundles"');
});

it('shows only bundles that save something', function (): void {
    ['turka' => $turka] = coffeeSet();
    upsellOn();
    makeBundle([[$turka, 2]], BundlePriceMode::Fixed, null, ['name' => 'Без выгоды', 'base_price' => '2580.00']);
    makeBundle([[$turka, 3]], BundlePriceMode::Fixed, null, ['name' => 'Дороже', 'base_price' => '9000.00']);

    expect(productHtml($turka))->not->toContain('Без выгоды', 'Дороже');
});

it('tells a viewer nothing about a component closed to the group (NF-143)', function (): void {
    ['turka' => $turka, 'spoon' => $spoon] = coffeeSet();
    upsellOn();
    configureGuest([], CategoryAccessMode::AllExcept, [$spoon->category]);

    $html = productHtml($turka);
    $block = substr($html, (int) strpos($html, 'data-related="in-bundles"'));
    $block = substr($block, 0, (int) strpos($block, '</section>'));

    expect($block)->toContain('Набор для кофе')->not->toContain('Ложка', Money::format(275000), '<s ');
});

it('looks up at most the first variants of a card, the opened one among them', function (): void {
    ['turka' => $turka] = coffeeSet();
    upsellOn();
    $colour = optionWith('Цвет', ['a', 'b']);
    $card = variantCard([], $colour);
    $variant = variantOf($card, [$colour->values[0]], ['stock_qty' => 9]);
    makeBundle([[$variant, 2]], attributes: ['name' => 'Набор вариантов']);

    DB::enableQueryLog();
    app(BundleUpsell::class)->find($card->refresh(), range(1000, 1099));
    $sql = collect(DB::getQueryLog())->pluck('query')->first(fn (string $query): bool => str_contains($query, 'bundle_items'));
    DB::disableQueryLog();

    expect(substr_count(strtolower($sql), 'union all'))->toBe(BundleUpsell::VARIANTS - 1);
});

it('shows a bundle without stock while the shop sells on backorder (BN-26)', function (): void {
    ['bundle' => $set, 'turka' => $turka] = coffeeSet();
    upsellOn();
    $set->forceFill(['stock_qty' => 0])->save();

    expect(productHtml($turka))->not->toContain('data-related="in-bundles"');

    sales(['allow_backorder' => true]);

    expect(productHtml($turka))->toContain('data-related="in-bundles"', 'Набор для кофе');
});
