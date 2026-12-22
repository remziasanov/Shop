<?php

declare(strict_types=1);

use App\Enums\PriceDisplayMode;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    generalSettings(['shop_name' => 'Лавка Тест']);
});

function ldProduct(string $html): array
{
    preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);

    return collect($m[1])->map(fn (string $json): array => json_decode($json, true, 512, JSON_THROW_ON_ERROR))->firstWhere('@type', 'Product');
}

function ldShirt(): array
{
    $color = optionWith('Цвет', ['Красный', 'Синий'], color: true);
    $size = optionWith('Размер', ['M']);
    $card = variantCard(['name' => 'Футболка'], $color, $size);

    return [
        $card,
        variantOf($card, [$color->values[0], $size->values[0]], ['sku' => 'TS-RED', 'barcode' => '4006381333931', 'stock_qty' => 3]),
        variantOf($card, [$color->values[1], $size->values[0]], ['sku' => 'TS-BLUE', 'barcode' => '123', 'stock_qty' => 0, 'base_price' => '1200.00']),
    ];
}

it('adds condition and seller to the offer of a product without variants (FD-24)', function (): void {
    $product = feedProduct('Лампа', ['sku' => 'L-1', 'brand' => 'Север']);

    $data = ldProduct($this->get(route('product.show', $product->slug))->assertOk()->getContent());

    expect($data['sku'])->toBe('L-1')
        ->and($data['brand']['name'])->toBe('Север')
        ->and($data['offers']['itemCondition'])->toBe('https://schema.org/NewCondition')
        ->and($data['offers']['seller'])->toBe(['@type' => 'Organization', 'name' => 'Лавка Тест']);
});

it('lists one offer per active variant inside the AggregateOffer (FD-24)', function (): void {
    [$card, $red, $blue] = ldShirt();

    $offers = ldProduct($this->get(route('product.show', $card->slug))->assertOk()->getContent())['offers'];

    expect($offers['@type'])->toBe('AggregateOffer')
        ->and($offers['offerCount'])->toBe(2)
        ->and($offers['itemCondition'])->toBe('https://schema.org/NewCondition')
        ->and($offers['offers'])->toHaveCount(2)
        ->and($offers['offers'][0])->toMatchArray([
            '@type' => 'Offer', 'name' => 'Красный, M', 'sku' => 'TS-RED', 'gtin' => '4006381333931', 'price' => '1000.00',
            'priceCurrency' => 'RUB', 'availability' => 'https://schema.org/InStock', 'url' => route('product.show', $card->slug).'?variant='.$red->id,
        ])
        // A wrong barcode gives no gtin.
        ->and($offers['offers'][1])->not->toHaveKey('gtin')
        ->and($offers['offers'][1]['price'])->toBe('1200.00')
        ->and($offers['offers'][1]['availability'])->toBe('https://schema.org/OutOfStock');
});

it('gives one Offer with the gtin for ?variant= (FD-24)', function (): void {
    [$card, $red] = ldShirt();

    $offer = ldProduct($this->get(route('product.show', $card->slug).'?variant='.$red->id)->getContent())['offers'];

    expect($offer['@type'])->toBe('Offer')
        ->and($offer['gtin'])->toBe('4006381333931')
        ->and($offer['seller']['name'])->toBe('Лавка Тест')
        ->and($offer)->not->toHaveKey('offers');
});

it('lists at most 50 variant offers (FD-24)', function (): void {
    $size = optionWith('Рост', array_map(fn (int $i): string => 'R'.$i, range(1, 60)));
    $card = variantCard([], $size);
    foreach ($size->values as $i => $value) {
        variantOf($card, [$value], ['sku' => 'S-'.$i]);
    }

    $offers = ldProduct($this->get(route('product.show', $card->slug))->getContent())['offers'];

    expect($offers['offerCount'])->toBe(60)->and($offers['offers'])->toHaveCount(50);
});

it('shows a group without prices no price in any offer (FD-25)', function (): void {
    [$card] = ldShirt();
    configureGuest(['price_display' => PriceDisplayMode::Request]);

    $html = $this->get(route('product.show', $card->slug))->assertOk()->getContent();
    $offers = ldProduct($html)['offers'];

    expect($offers['offers'])->toHaveCount(2)
        ->and($offers['offers'][0]['sku'])->toBe('TS-RED')
        ->and($offers['offers'][0]['availability'])->not->toBeNull()
        ->and(json_encode($offers))->not->toContain('price');
});

it('adds no query for the variant offers (FD-25)', function (): void {
    [$card] = ldShirt();
    DB::enableQueryLog();
    $this->get(route('product.show', $card->slug))->assertOk();
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($queries)->toBeLessThanOrEqual(30);
});
