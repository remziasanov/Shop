<?php

declare(strict_types=1);

use App\Enums\ContractPriceMode;
use App\Enums\PriceSource;
use App\Models\CustomerGroup;
use App\Models\PriceListItem;
use App\Models\ProductVariant;
use App\Services\Pricing\ContractList;
use App\Services\Pricing\PriceResolver;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * A product of 1 000 ₽ with a group price of 900 (discount 10 %), a group tier of 800 from 10 and contract rows.
 *
 * @param  list<array{0: int, 1: string}>  $rows  min_qty and price of the contract
 */
function contractCase(ContractPriceMode $mode, array $rows): array
{
    contractsOn($mode);
    $group = CustomerGroup::factory()->discount(10)->create();
    $product = gpProduct('1000.00');
    gpTier($product, $group, 10, '800.00');
    $list = contractList(array_map(fn (array $row): array => [$product, $row[0], $row[1]], $rows));
    $viewer = clone $group;
    $viewer->contractList = new ContractList($list->id, $mode);

    return [$product, $viewer, $list];
}

// CP-03, CP-12: the order of sources for both modes, the contract above and below the group price and tiers.
it('takes the sources in the order of CP-03', function (ContractPriceMode $mode, array $rows, int $qty, int $price, PriceSource $source, ?int $tier): void {
    [$product, $viewer, $list] = contractCase($mode, $rows);
    $resolved = app(PriceResolver::class)->resolve($product, $viewer, $qty);

    expect($resolved->unitPrice)->toBe($price)->and($resolved->source)->toBe($source)->and($resolved->tierMinQty)->toBe($tier)
        ->and($resolved->priceListId)->toBe($source === PriceSource::Contract ? $list->id : null);
})->with([
    'fixed, contract above the group price' => [ContractPriceMode::Fixed, [[1, '950.00']], 1, 95_000, PriceSource::Contract, null],
    'fixed, contract below' => [ContractPriceMode::Fixed, [[1, '850.00']], 1, 85_000, PriceSource::Contract, null],
    'fixed, contract above the group tier' => [ContractPriceMode::Fixed, [[1, '850.00']], 10, 85_000, PriceSource::Contract, null],
    'fixed, contract tier' => [ContractPriceMode::Fixed, [[1, '850.00'], [20, '700.00']], 20, 70_000, PriceSource::Contract, 20],
    'fixed, below the first contract tier' => [ContractPriceMode::Fixed, [[5, '850.00']], 4, 90_000, PriceSource::GroupDiscount, null],
    'best, contract above the group price' => [ContractPriceMode::Best, [[1, '950.00']], 1, 90_000, PriceSource::GroupDiscount, null],
    'best, contract below' => [ContractPriceMode::Best, [[1, '850.00']], 1, 85_000, PriceSource::Contract, null],
    'best, tie goes to the contract' => [ContractPriceMode::Best, [[1, '900.00']], 1, 90_000, PriceSource::Contract, null],
    'best, group tier lower' => [ContractPriceMode::Best, [[1, '850.00']], 10, 80_000, PriceSource::Tier, 10],
    'best, contract tier lower than the group tier' => [ContractPriceMode::Best, [[10, '750.00']], 10, 75_000, PriceSource::Contract, 10],
]);

it('hints at the first quantity that is cheaper, the tiers of the list included (GP-11)', function (): void {
    [$product, $viewer] = contractCase(ContractPriceMode::Fixed, [[1, '850.00'], [30, '600.00']]);
    $resolved = app(PriceResolver::class)->resolve($product, $viewer, 25);

    // The group tier of 800 at 10 is passed by the contract; the next cheaper step is the contract tier.
    expect($resolved->nextTier?->minQty)->toBe(30)->and($resolved->nextTier?->price)->toBe(60_000);
});

// CP-06: a variant with a row of its own ignores the rows of the card entirely.
it('gives a variant only its own rows when it has any', function (): void {
    contractsOn();
    $group = CustomerGroup::factory()->create();
    $product = gpProduct('1000.00', ['has_variants' => true]);
    $own = ProductVariant::factory()->create(['product_id' => $product->id, 'base_price' => '1000.00']);
    $other = ProductVariant::factory()->create(['product_id' => $product->id, 'base_price' => '1000.00']);
    $list = contractList([[$product, 1, '700.00'], [$product, 10, '600.00'], [$own, 20, '500.00']]);
    $viewer = clone $group;
    $viewer->contractList = new ContractList($list->id, ContractPriceMode::Fixed);
    $price = fn (ProductVariant $unit, int $qty): int => app(PriceResolver::class)->resolve($unit->setRelation('product', $product), $viewer, $qty)->unitPrice;

    expect($price($own, 1))->toBe(100_000)->and($price($own, 20))->toBe(50_000)
        ->and($price($other, 1))->toBe(70_000)->and($price($other, 10))->toBe(60_000);
});

it('does not apply a list that is off, not started or ended, the days counted in the shop time zone (CP-07)', function (): void {
    config(['app.timezone' => 'Asia/Vladivostok']);
    $product = gpProduct('1000.00');
    [, , $list] = contractCase(ContractPriceMode::Fixed, []);
    PriceListItem::factory()->create(['price_list_id' => $list->id, 'product_id' => $product->id, 'price' => '500.00']);
    $viewer = clone CustomerGroup::factory()->create();
    $viewer->contractList = new ContractList($list->id, ContractPriceMode::Fixed);
    $price = fn (): int => app(PriceResolver::class)->resolve($product, $viewer, 1)->unitPrice;
    $list->forceFill(['valid_from' => '2027-01-10', 'valid_until' => '2027-01-20'])->save();

    // 10 January 00:00 in Vladivostok is 9 January 14:00 UTC.
    $this->travelTo(CarbonImmutable::parse('2027-01-09 13:59:00', 'UTC'));
    expect($price())->toBe(100_000);
    $this->travelTo(CarbonImmutable::parse('2027-01-09 14:00:00', 'UTC'));
    expect($price())->toBe(50_000);
    // 20 January ends at 14:00 UTC.
    $this->travelTo(CarbonImmutable::parse('2027-01-20 13:59:00', 'UTC'));
    expect($price())->toBe(50_000);
    $this->travelTo(CarbonImmutable::parse('2027-01-20 14:00:00', 'UTC'));
    expect($price())->toBe(100_000);

    $this->travelTo(CarbonImmutable::parse('2027-01-15 00:00:00', 'UTC'));
    $list->forceFill(['is_active' => false])->save();
    expect($price())->toBe(100_000);
});
