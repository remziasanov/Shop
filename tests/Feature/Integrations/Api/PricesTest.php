<?php

declare(strict_types=1);

use App\Enums\ApiAbility;
use App\Enums\BundlePriceMode;
use App\Enums\PriceChangeSource;
use App\Filament\Resources\PriceHistory\Pages\ListPriceHistory;
use App\Models\CustomerGroup;
use App\Models\PriceHistory;
use App\Models\Product;
use App\Models\ProductPriceTier;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

beforeEach(function (): void {
    apiOn();
    [$this->apiToken, $this->token] = apiToken([ApiAbility::PricesRead, ApiAbility::PricesWrite]);
});

function putPrices(array $items): TestResponse
{
    return apiCall(test(), 'PUT', 'prices', test()->token, ['items' => $items]);
}

/** @return list<string> */
function priceResults(array $items): array
{
    return array_column(putPrices($items)->assertOk()->json('items'), 'result');
}

it('changes the base price like an import row, with history of the token (API-08)', function (): void {
    $product = Product::factory()->create(['sku' => 'A-1', 'base_price' => '100.00', 'compare_at_price' => null]);

    expect(priceResults([['sku' => 'A-1', 'price' => '1234.5', 'compare_at_price' => '1500']]))->toBe(['ok']);

    $history = PriceHistory::query()->orderBy('field')->get();
    expect($product->fresh()->base_price)->toBe('1234.50')
        ->and($product->fresh()->final_price)->toBe('1234.50')
        ->and($product->fresh()->display_old_price)->toBe('1500.00')
        ->and($history->pluck('field')->all())->toBe(['base_price', 'compare_at_price'])
        ->and($history->pluck('source')->unique()->values()->all())->toBe([PriceChangeSource::Api])
        ->and($history->pluck('api_token_id')->unique()->values()->all())->toBe([$this->apiToken->id])
        ->and($history->pluck('user_id')->unique()->values()->all())->toBe([null]);

    expect(priceResults([['sku' => 'A-1', 'price' => '1234.50']]))->toBe(['unchanged'])
        ->and(priceResults([['sku' => 'A-1', 'price' => '1234.50', 'compare_at_price' => null]]))->toBe(['ok'])
        ->and($product->fresh()->compare_at_price)->toBeNull();

    apiCall($this, 'GET', 'prices?sku=A-1', $this->token)->assertOk()
        ->assertJsonPath('items.0.price', '1234.50')->assertJsonPath('items.0.compare_at_price', null)->assertJsonPath('items.0.final_price', '1234.50');
});

it('takes prices only as strings with at most two decimals in range (NF-180, API-08)', function (mixed $price): void {
    $product = Product::factory()->create(['sku' => 'A-1', 'base_price' => '100.00']);

    expect(priceResults([['sku' => 'A-1', 'price' => $price]]))->toBe(['invalid'])
        ->and($product->fresh()->base_price)->toBe('100.00');
})->with([[1234.5], [1234], ['1.234'], ['0'], ['0.00'], ['-1'], ['10000000'], ['1,5'], [' 10'], [null], ['1e3']]);

it('accepts the bounds', function (): void {
    $product = Product::factory()->create(['sku' => 'A-1', 'base_price' => '100.00']);

    expect(priceResults([['sku' => 'A-1', 'price' => '9999999.99']]))->toBe(['ok'])
        ->and(priceResults([['sku' => 'A-1', 'price' => '0.01']]))->toBe(['ok'])
        ->and($product->fresh()->base_price)->toBe('0.01');
});

it('changes the price of a variant and the aggregates of its card (API-08)', function (): void {
    $size = optionWith('Размер', ['S', 'M']);
    $card = variantCard(['sku' => 'CARD', 'base_price' => '1000.00'], $size);
    $a = variantOf($card, [$size->values[0]], ['sku' => 'V-A']);
    variantOf($card, [$size->values[1]], ['sku' => 'V-B']);

    expect(priceResults([['sku' => 'V-A', 'price' => '700.00'], ['sku' => 'CARD', 'price' => '1.00']]))->toBe(['ok', 'is_card'])
        ->and(ProductVariant::query()->find($a->id)->final_price)->toBe('700.00')
        ->and(Product::query()->find($card->id)->final_price)->toBe('700.00')
        ->and(PriceHistory::query()->where('variant_id', $a->id)->value('api_token_id'))->toBe($this->apiToken->id);
});

it('refuses a price of a calculated bundle and allows a fixed one (API-08)', function (): void {
    Product::factory()->bundle(BundlePriceMode::Percent, '10')->create(['sku' => 'CALC']);
    Product::factory()->bundle(BundlePriceMode::Fixed)->create(['sku' => 'FIX', 'base_price' => '10.00']);

    expect(priceResults([['sku' => 'CALC', 'price' => '5'], ['sku' => 'FIX', 'price' => '5'], ['sku' => 'NO', 'price' => '5']]))
        ->toBe(['is_bundle_auto', 'ok', 'not_found']);
});

it('sets a group price and tiers through PriceTierService with its checks (API-08)', function (): void {
    $product = Product::factory()->create(['sku' => 'A-1', 'base_price' => '1000.00']);
    $group = CustomerGroup::factory()->create(['code' => 'api-opt']);

    expect(priceResults([['sku' => 'A-1', 'price' => '900', 'group' => 'api-opt']]))->toBe(['ok'])
        ->and(priceResults([['sku' => 'A-1', 'price' => '800', 'group' => 'api-opt', 'min_qty' => 10]]))->toBe(['ok'])
        ->and(priceResults([['sku' => 'A-1', 'price' => '800', 'group' => 'api-opt', 'min_qty' => 10]]))->toBe(['unchanged'])
        // A tier above the smaller quantity is refused by the service.
        ->and(priceResults([['sku' => 'A-1', 'price' => '950', 'group' => 'api-opt', 'min_qty' => 20]]))->toBe(['invalid'])
        ->and(priceResults([['sku' => 'A-1', 'price' => '1', 'group' => 'nope']]))->toBe(['unknown_group'])
        ->and(priceResults([['sku' => 'A-1', 'price' => '1', 'price_list' => 'P1']]))->toBe(['forbidden_price_list'])
        ->and(priceResults([['sku' => 'A-1', 'price' => '1', 'min_qty' => 2]]))->toBe(['invalid']);

    expect(ProductPriceTier::query()->where('customer_group_id', $group->id)->orderBy('min_qty')->pluck('price', 'min_qty')->all())
        ->toBe([1 => '900.00', 10 => '800.00'])
        ->and($product->fresh()->base_price)->toBe('1000.00')
        ->and(PriceHistory::query()->where('customer_group_id', $group->id)->pluck('api_token_id')->unique()->all())->toBe([$this->apiToken->id]);
});

it('refuses a base price change beyond the configured percent (API-08)', function (): void {
    apiOn(['api_max_price_change_percent' => 50]);
    $product = Product::factory()->create(['sku' => 'A-1', 'base_price' => '100.00']);

    expect(priceResults([['sku' => 'A-1', 'price' => '150.01'], ['sku' => 'A-1', 'price' => '49.99']]))->toBe(['too_large', 'too_large'])
        ->and(priceResults([['sku' => 'A-1', 'price' => '150.00']]))->toBe(['ok'])
        ->and($product->fresh()->base_price)->toBe('150.00');
});

it('shows «API: token name» in the price history without lazy loading (API-08)', function (): void {
    Product::factory()->create(['sku' => 'H-1', 'base_price' => '100.00']);
    Product::factory()->create(['sku' => 'H-2', 'base_price' => '100.00']);

    apiCall($this, 'PUT', 'prices', $this->token, ['items' => [['sku' => 'H-1', 'price' => '150.00'], ['sku' => 'H-2', 'price' => '160.00']]])->assertOk();
    $rows = PriceHistory::query()->where('api_token_id', $this->apiToken->id)->get();
    expect($rows)->toHaveCount(2);

    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(ListPriceHistory::class)
        ->assertOk()
        ->assertCanSeeTableRecords($rows)
        ->assertSee(__('api.source', ['name' => $this->apiToken->name]));
});
