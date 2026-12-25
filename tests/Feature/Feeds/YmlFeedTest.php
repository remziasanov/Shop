<?php

declare(strict_types=1);

use App\Enums\AgeRestriction;
use App\Enums\AttributeType;
use App\Enums\CategoryAccessMode;
use App\Enums\FeedAdultMode;
use App\Enums\FeedBuildStatus;
use App\Enums\FeedBuildTrigger;
use App\Enums\FeedCategoryMode;
use App\Enums\PriceDisplayMode;
use App\Enums\SalesMode;
use App\Enums\StorefrontSection;
use App\Models\Attribute;
use App\Models\Category;
use App\Models\CustomerGroup;
use App\Models\FeedBuild;
use App\Models\ProductVariant;
use App\Services\Catalog\CategoryTree;
use App\Services\Feeds\Gtin;
use App\Services\Feeds\YmlFeedBuilder;
use App\Services\Pricing\GroupPriceRecalculator;
use App\Settings\CatalogSettings;
use App\Settings\LegalSettings;
use App\Settings\SalesSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('local');
    config(['app.url' => 'https://shop.test']);
});

it('writes a yml_catalog of one currency with the shop block in order (FD-01, FD-13)', function (): void {
    feedSettings();
    generalSettings(['shop_name' => 'Лавка & Ко']);
    setSettings(LegalSettings::class, ['seller_details' => "ИП Тестов\nИНН 000000000000"]);
    $root = Category::factory()->create(['name' => 'Дом']);
    $product = feedProduct('Лампа', ['brand' => 'Север', 'sku' => 'LAMP-1', 'base_price' => '1290.50'], Category::factory()->childOf($root)->create(['name' => 'Свет']));

    $xml = builtFeed();

    expect($xml->getName())->toBe('yml_catalog')
        ->and((string) $xml['date'])->toMatch('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d$/');
    expect(array_map(fn (SimpleXMLElement $node): string => $node->getName(), iterator_to_array($xml->shop->children(), false)))
        ->toBe(['name', 'company', 'url', 'currencies', 'categories', 'offers']);
    expect((string) $xml->shop->name)->toBe('Лавка & Ко')
        ->and((string) $xml->shop->company)->toBe('ИП Тестов')
        ->and((string) $xml->shop->url)->toBe('https://shop.test')
        ->and((string) $xml->shop->currencies->currency['id'])->toBe('RUB')
        ->and((string) $xml->shop->currencies->currency['rate'])->toBe('1');

    $offer = feedOffers($xml)[(string) $product->id];
    expect((string) $offer['available'])->toBe('true')
        ->and($offer['group_id'])->toBeNull()
        ->and((string) $offer->vendor)->toBe('Север')
        ->and((string) $offer->vendorCode)->toBe('LAMP-1')
        ->and((string) $offer->url)->toBe('https://shop.test/product/'.$product->slug)
        ->and((string) $offer->price)->toBe('1290.50')
        ->and((string) $offer->currencyId)->toBe('RUB')
        ->and((string) $offer->categoryId)->toBe((string) $product->category_id)
        ->and((string) $offer->delivery)->toBe('true')
        ->and((string) $offer->pickup)->toBe('true')
        ->and(isset($offer->sales_notes))->toBeFalse()
        ->and(isset($offer->oldprice))->toBeFalse()
        ->and(isset($offer->barcode))->toBeFalse()
        ->and(isset($offer->count))->toBeFalse();

    // FD-04: the categories of the offers and their parents, parents first.
    $categories = iterator_to_array($xml->shop->categories->category, false);
    expect(array_map(fn (SimpleXMLElement $c): string => (string) $c, $categories))->toBe(['Дом', 'Свет'])
        ->and((string) $categories[1]['parentId'])->toBe((string) $root->id);

    $build = FeedBuild::query()->sole();
    expect($build->status)->toBe(FeedBuildStatus::Completed)
        ->and($build->offers_count)->toBe(1)
        ->and($build->bytes)->toBe(Storage::disk('local')->size(YmlFeedBuilder::PATH))
        ->and($build->finished_at)->not->toBeNull()
        ->and(Storage::disk('local')->files(YmlFeedBuilder::PARTS_DIRECTORY))->toBe([])
        ->and(Storage::disk('local')->files('feeds'))->toBe([YmlFeedBuilder::PATH]);
});

it('keeps everything the guest does not see out of the file (FD-03, NF-74)', function (): void {
    feedSettings();
    $visible = Category::factory()->create(['name' => 'Открытая']);
    $hidden = Category::factory()->create(['name' => 'СекретнаяКатегория']);
    $inactive = Category::factory()->inactive()->create(['name' => 'Выключенная']);
    feedProduct('Видимый', [], $visible);
    feedProduct('СкрытыйТовар', ['sku' => 'HIDDEN-SKU'], $hidden);
    feedProduct('ВВыключенной', [], $inactive);
    feedProduct('Неактивный', ['is_active' => false], $visible);
    feedProduct('Удалённый', [], $visible)->delete();
    feedProduct('ПоЗапросу', ['price_on_request' => true], $visible);
    feedProduct('Заявка', ['sales_mode' => SalesMode::Inquiry], $visible);
    feedProduct('Витрина', ['sales_mode' => SalesMode::Showcase], $visible);
    feedProduct('Бесплатный', ['base_price' => '0.00'], $visible);
    feedProduct('Резерв', ['sales_mode' => SalesMode::Reservation], $visible);
    configureGuest([], CategoryAccessMode::AllExcept, [$hidden]);

    $xml = builtFeed();
    $raw = (string) Storage::disk('local')->get(YmlFeedBuilder::PATH);

    expect(feedNames($xml))->toBe(['Видимый', 'Резерв'])
        ->and($raw)->not->toContain('СекретнаяКатегория')
        ->and($raw)->not->toContain('СкрытыйТовар')
        ->and($raw)->not->toContain('HIDDEN-SKU');
    expect(FeedBuild::query()->latest('id')->firstOrFail()->skipped)->toEqual(['sales_mode' => 3, 'no_price' => 1]);
});

it('uses the guest price and never a tier or another group price (FD-07)', function (): void {
    feedSettings();
    $guest = guestGroup();
    $guest->update(['default_discount_percent' => 10]);
    $product = feedProduct('Лампа', ['base_price' => '1000.00']);
    $other = CustomerGroup::factory()->create();
    gpTier($product, $guest, 5, '500.00');
    gpTier($product, $other, 1, '123.45');
    app(GroupPriceRecalculator::class)->recalculate([$product->id]);

    $offer = feedOffers(builtFeed())[(string) $product->id];

    expect((string) $offer->price)->toBe('900.00')
        ->and((string) Storage::disk('local')->get(YmlFeedBuilder::PATH))->not->toContain('500.00')->not->toContain('123.45');
});

it('writes oldprice only for a discount of 5 to 95 percent (FD-05)', function (string $price, string $compare, ?string $old): void {
    feedSettings();
    $product = feedProduct('Лампа', ['base_price' => $price, 'compare_at_price' => $compare]);

    $offer = feedOffers(builtFeed())[(string) $product->id];

    expect(isset($offer->oldprice) ? (string) $offer->oldprice : null)->toBe($old);
})->with([
    'exactly 5%' => ['950.00', '1000.00', '1000.00'],
    'just under 5%' => ['950.01', '1000.00', null],
    'exactly 95%' => ['50.00', '1000.00', '1000.00'],
    'over 95%' => ['49.99', '1000.00', null],
]);

it('publishes one offer per active variant with options, barcode and ?variant= (FD-06)', function (): void {
    feedSettings();
    $color = optionWith('Цвет', ['Красный', 'Синий'], color: true);
    $size = optionWith('Размер', ['M']);
    $card = variantCard(['name' => 'Футболка'], $color, $size);
    $red = variantOf($card, [$color->values[0], $size->values[0]], ['sku' => 'TS-RED', 'barcode' => '4006381333931', 'stock_qty' => 3]);
    $blue = variantOf($card, [$color->values[1], $size->values[0]], ['sku' => 'TS-BLUE', 'barcode' => '4006381333932', 'stock_qty' => 0]);
    variantOf($card, [$color->values[1], $size->values[0]], ['sku' => 'TS-OFF', 'is_active' => false, 'combo_hash' => 'x']);
    $common = feedPhoto($card, 1);
    $blueOnly = feedPhoto($card, 0, $color->values[1]->id);
    $redOnly = feedPhoto($card, 2, $color->values[0]->id);
    feedSettings(['feed_in_stock_only' => false]);

    $offers = feedOffers(builtFeed());

    expect(array_keys($offers))->toBe([$card->id.'v'.$red->id, $card->id.'v'.$blue->id]);
    $first = $offers[$card->id.'v'.$red->id];
    expect((string) $first['group_id'])->toBe((string) $card->id)
        ->and((string) $first->name)->toBe('Футболка, Цвет: Красный, Размер: M')
        ->and((string) $first->url)->toBe('https://shop.test/product/'.$card->slug.'?variant='.$red->id)
        ->and((string) $first->vendorCode)->toBe('TS-RED')
        ->and((string) $first->barcode)->toBe('4006381333931')
        ->and((string) $first['available'])->toBe('true')
        ->and((string) $first->param[0]['name'])->toBe('Цвет')
        ->and((string) $first->param[0])->toBe('Красный')
        ->and((string) $first->param[1])->toBe('M');
    // VR-11: the photos of the colour first, then the common ones.
    expect(array_map(strval(...), iterator_to_array($first->picture, false)))->toBe([$redOnly->urlLarge(), $common->urlLarge()]);

    $second = $offers[$card->id.'v'.$blue->id];
    expect((string) $second['available'])->toBe('false')
        // A wrong check digit is not published.
        ->and(isset($second->barcode))->toBeFalse()
        ->and((string) $second->picture[0])->toBe($blueOnly->urlLarge());
});

it('drops a card whose variants are all filtered out (FD-06)', function (): void {
    feedSettings();
    $size = optionWith('Размер', ['M']);
    $card = variantCard(['name' => 'Пусто'], $size);
    variantOf($card, [$size->values[0]], ['stock_qty' => 0]);
    feedProduct('Есть');

    expect(feedNames(builtFeed()))->toBe(['Есть'])
        ->and(FeedBuild::query()->sole()->skipped)->toBe(['unavailable' => 1]);
});

it('takes availability from the sales rules, backorder is not available (FD-07)', function (): void {
    setSettings(SalesSettings::class, ['allow_backorder' => true]);
    feedSettings(['feed_in_stock_only' => false]);
    $backorder = feedProduct('ПодЗаказ', ['stock_qty' => 0]);
    $reserved = feedProduct('Занят', ['stock_qty' => 2, 'reserved_qty' => 2, 'sales_mode' => SalesMode::Reservation]);
    $untracked = feedProduct('БезУчёта', ['stock_qty' => null]);

    $offers = feedOffers(builtFeed());

    expect((string) $offers[(string) $backorder->id]['available'])->toBe('false')
        ->and((string) $offers[(string) $reserved->id]['available'])->toBe('false')
        ->and((string) $offers[(string) $untracked->id]['available'])->toBe('true');

    feedSettings(['feed_in_stock_only' => true]);
    expect(feedNames(builtFeed()))->toBe(['БезУчёта']);
});

it('keeps only products with photos, at most 10 pictures per offer (FD-07)', function (): void {
    feedSettings(['feed_with_photo_only' => true]);
    $with = feedProduct('СФото');
    foreach (range(1, 17) as $i) {
        feedPhoto($with, $i);
    }
    feedProduct('БезФото');

    $xml = builtFeed();

    expect(feedNames($xml))->toBe(['СФото'])
        ->and(count(feedOffers($xml)[(string) $with->id]->picture))->toBe(10)
        ->and(FeedBuild::query()->sole()->skipped)->toBe(['no_photo' => 1]);
});

it('marks 16+ and handles 18+ by the setting (FD-07)', function (): void {
    feedSettings();
    $teen = feedProduct('Шестнадцать', ['age_restriction' => AgeRestriction::Age16]);
    $adultCategory = Category::factory()->create(['age_restriction' => AgeRestriction::Age18]);
    $adult = feedProduct('Восемнадцать', [], $adultCategory);

    $offers = feedOffers(builtFeed());
    expect(array_keys($offers))->toBe([$teen->id])
        ->and((string) $offers[(string) $teen->id]->age)->toBe('16')
        ->and((string) $offers[(string) $teen->id]->age['unit'])->toBe('year')
        ->and(isset($offers[(string) $teen->id]->adult))->toBeFalse()
        ->and(FeedBuild::query()->sole()->skipped)->toBe(['adult' => 1]);

    feedSettings(['feed_adult_mode' => FeedAdultMode::Mark]);
    $offer = feedOffers(builtFeed())[(string) $adult->id];
    expect((string) $offer->adult)->toBe('true')->and((string) $offer->age)->toBe('18');
});

it('filters by the chosen categories with their subcategories (FD-02)', function (FeedCategoryMode $mode, array $expected): void {
    $parent = Category::factory()->create();
    $child = Category::factory()->childOf($parent)->create();
    $other = Category::factory()->create();
    feedProduct('Родитель', [], $parent);
    feedProduct('Дочерний', [], $child);
    feedProduct('Другой', [], $other);
    feedSettings(['feed_category_mode' => $mode, 'feed_category_ids' => [$parent->id]]);

    expect(feedNames(builtFeed()))->toBe($expected);
})->with([
    'all' => [FeedCategoryMode::All, ['Родитель', 'Дочерний', 'Другой']],
    'only' => [FeedCategoryMode::Only, ['Родитель', 'Дочерний']],
    'except' => [FeedCategoryMode::Except, ['Другой']],
]);

it('cleans text: markup, XML characters and control characters (FD-05, FD-13)', function (): void {
    feedSettings(['feed_sales_notes' => 'Предоплата <50%> & "всё"']);
    $product = feedProduct("Ла\x01мпа <b> & \"к\"\x0Bавычки", [
        'description' => "<p>Первый</p><p>Второй &amp; третий\x02</p><script>alert(1)</script>",
        'brand' => "Сев\x00ер",
    ]);

    $offer = feedOffers(builtFeed())[(string) $product->id];

    expect((string) $offer->name)->toBe('Лампа <b> & "к"авычки')
        ->and((string) $offer->vendor)->toBe('Север')
        ->and((string) $offer->description)->toBe('Первый Второй & третий')
        ->and((string) $offer->sales_notes)->toBe('Предоплата <50%> & "всё"');
});

it('cuts name and description and falls back to the short one (FD-05)', function (): void {
    feedSettings();
    $product = feedProduct(str_repeat('Я', 200), ['description' => '', 'short_description' => 'Кратко '.str_repeat('о', 3200)]);

    $offer = feedOffers(builtFeed())[(string) $product->id];

    expect(mb_strlen((string) $offer->name))->toBe(150)
        ->and(mb_strlen((string) $offer->description))->toBe(3000);
});

it('writes characteristics as param, numbers with their unit (FD-05)', function (): void {
    feedSettings();
    Attribute::factory()->create(['name' => 'Мощность', 'type' => AttributeType::Number, 'unit' => 'Вт']);
    $product = feedProduct('Лампа');
    DB::table('products')->where('id', $product->id)->update(['attributes' => json_encode([
        ['name' => 'Мощность', 'value' => '50 Вт'],
        ['name' => 'Цоколь', 'value' => 'E27'],
    ], JSON_UNESCAPED_UNICODE)]);

    $offer = feedOffers(builtFeed())[(string) $product->id];

    expect((string) $offer->param[0])->toBe('50')
        ->and((string) $offer->param[0]['unit'])->toBe('Вт')
        ->and((string) $offer->param[1])->toBe('E27')
        ->and($offer->param[1]['unit'])->toBeNull();
});

it('skips the feed and removes the file when the guest has no catalog or no prices (FD-03)', function (array $group, string $reason): void {
    feedSettings();
    feedProduct('Лампа');
    builtFeed();
    expect(publishedFeed())->not->toBeNull();

    configureGuest($group);
    app(YmlFeedBuilder::class)->buildNow();

    expect(publishedFeed())->toBeNull()
        ->and(FeedBuild::query()->latest('id')->firstOrFail()->status)->toBe(FeedBuildStatus::Skipped)
        ->and(FeedBuild::query()->latest('id')->firstOrFail()->error)->toBe(__('feed.errors.'.$reason));
})->with([
    'no catalog' => [['visible_sections' => [StorefrontSection::Promotions->value]], 'no_catalog'],
    'no prices' => [['price_display' => PriceDisplayMode::Request], 'no_prices'],
]);

it('removes the file and reports «empty» when nothing qualifies (FD-08)', function (): void {
    feedSettings();
    $product = feedProduct('Лампа');
    builtFeed();
    $product->update(['is_active' => false]);

    expect(builtFeed())->toBeNull()
        ->and(FeedBuild::query()->latest('id')->firstOrFail()->status)->toBe(FeedBuildStatus::Empty);
});

it('checks barcode check digits (FD-06)', function (string $barcode, bool $valid): void {
    expect(Gtin::isValid($barcode))->toBe($valid);
})->with([
    ['4006381333931', true], ['96385074', true], ['036000291452', true], ['10012345000017', true],
    ['4006381333932', false], ['1234567', false], ['40063813339310000', false], ['abcdefgh', false],
]);

it('reads each chunk with at most 12 queries, however many variants and photos (NF-76)', function (): void {
    feedSettings(['feed_with_photo_only' => true]);
    $size = optionWith('Размер', ['S', 'M', 'L', 'XL', 'XXL']);
    $color = optionWith('Цвет', ['Красный'], color: true);
    $counts = [];

    foreach ([2, 6] as $cards) {
        for ($i = 0; $i < $cards; $i++) {
            $card = variantCard([], $size, $color);
            foreach ($size->values as $value) {
                variantOf($card, [$value, $color->values[0]], ['stock_qty' => 5]);
            }
            foreach (range(1, 4) as $j) {
                feedPhoto($card, $j);
            }
        }

        $builder = app(YmlFeedBuilder::class)->withChunk(100);
        $build = $builder->start(FeedBuildTrigger::Manual);
        app(CategoryTree::class)->nodes();
        // Settings are cached on a server; `Product::scopeActive()` reads the bundle switch from them.
        app(CatalogSettings::class)->bundles_enabled;
        DB::flushQueryLog();
        DB::enableQueryLog();
        $builder->step($build->run, 0);
        $counts[] = count(DB::getQueryLog());
        DB::disableQueryLog();
        $builder->finish($build->run);
    }

    expect($counts[0])->toBeLessThanOrEqual(12)
        // The number of queries does not grow with the cards, variants and photos of a chunk.
        ->and($counts[1])->toBeLessThanOrEqual($counts[0])
        ->and(ProductVariant::query()->count())->toBe(40);
});
