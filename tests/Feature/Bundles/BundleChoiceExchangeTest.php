<?php

declare(strict_types=1);

use App\Enums\DiscountFloor;
use App\Models\BundleItem;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\FeedBuild;
use App\Models\Import;
use App\Models\ImportIssue;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Bundles\BundleAggregator;
use App\Services\Bundles\BundleLoader;
use App\Services\Cart\CartPricing;
use App\Services\Cart\CartService;
use App\Services\Export\CatalogExporter;
use App\Services\Export\ImportTemplateBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Spatie\SimpleExcel\SimpleExcelReader;
use Tests\Support\ImportFiles;
use Tests\Support\ImportHarness;

/*
 * BN-70, BN-71, BN-72, BN-63 (version 3.6.1, part 2): files, the feed, «Купите вместе» and «Выгоднее в комплекте».
 */

beforeEach(function (): void {
    Storage::fake('local');
    Queue::fake();
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
});

/** @param  list<list<string|int|float|null>>  $rows */
function choiceImport(array $rows, bool $dryRun = false): Import
{
    return ImportHarness::run(ImportHarness::analyzed(ImportFiles::csv([['Артикул', 'Название', 'Категория', 'Цена', 'Состав комплекта', 'Скидка комплекта'], ...$rows]), ['dry_run' => $dryRun]));
}

/** @return list<array<string, mixed>> the composition as rows of skus */
function choiceComposition(string $sku): array
{
    $bundle = Product::query()->where('sku', $sku)->sole();
    $rows = app(BundleLoader::class)->rows([$bundle->id], true)[$bundle->id] ?? [];

    return array_map(fn (BundleItem $row): array => [
        'sku' => $row->variant_id === null ? Product::query()->whereKey($row->product_id)->value('sku') : ProductVariant::query()->whereKey($row->variant_id)->value('sku'),
        'qty' => $row->qty,
        'choice' => $row->choice->value,
        'list' => DB::table('product_variants')->whereIn('id', $row->choiceList ?? [])->orderBy('sku')->pluck('sku')->all(),
    ], $rows);
}

it('imports «CARD[*]» and «CARD[A|B]», the dry run telling what the real run does (BN-70)', function (): void {
    ['bundle' => $bundle] = choiceSet();
    $rows = [
        ['SET-ANY', 'Набор любой', 'Посуда', '', 'SCARF; SHIRT[*]×2', '10%'],
        ['SET-LIST', 'Набор из списка', 'Посуда', '', 'SCARF; SHIRT[SHIRT-M|SHIRT-L]', '10%'],
        ['SET-WORD', 'Набор', 'Посуда', '', 'SCARF; SHIRT[все] x2', '10%'],
        ['BAD-ONE', 'Плохой', 'Посуда', '', 'SCARF; SHIRT[SHIRT-M]', '10%'],
        ['BAD-FOREIGN', 'Плохой', 'Посуда', '', 'SCARF; SHIRT[SHIRT-M|NOPE]', '10%'],
        ['BAD-PLAIN', 'Плохой', 'Посуда', '', 'SCARF[*]; SHIRT[*]', '10%'],
        ['BAD-TWICE', 'Плохой', 'Посуда', '', 'SHIRT[*]; SHIRT[*]', '10%'],
        ['BAD-CARD', 'Плохой', 'Посуда', '', 'SCARF; NOPE[*]', '10%'],
    ];

    $dry = choiceImport($rows, true);
    $messages = fn (Import $import): array => ImportIssue::query()->where('import_id', $import->id)->orderBy('row_number')->pluck('message', 'row_number')->all();
    expect([$dry->created_count, $dry->error_count])->toBe([3, 5])->and(Product::query()->where('sku', 'SET-ANY')->exists())->toBeFalse();

    $real = choiceImport($rows);
    expect([$real->created_count, $real->error_count])->toBe([3, 5])
        ->and($messages($real))->toBe($messages($dry))
        ->and($messages($real))->toMatchArray([
            5 => __('bundles.errors.choice_list_min'),
            6 => __('bundles.errors.choice_foreign'),
            8 => __('bundles.errors.duplicate'),
            9 => __('import.errors.composition_unknown', ['sku' => 'NOPE[*]']),
        ])
        ->and(choiceComposition('SET-ANY')[1])->toBe(['sku' => 'SHIRT', 'qty' => 2, 'choice' => 'any', 'list' => []])
        ->and(choiceComposition('SET-LIST')[1])->toBe(['sku' => 'SHIRT', 'qty' => 1, 'choice' => 'list', 'list' => ['SHIRT-L', 'SHIRT-M']])
        ->and(choiceComposition('SET-WORD')[1]['qty'])->toBe(2);

    // A row that changes only the discount keeps the choosable composition.
    $version = $bundle->refresh()->bundle_version;
    $update = choiceImport([['FAN', '', '', '', '', '20%']]);
    expect($update->error_count)->toBe(0)->and($bundle->refresh()->bundle_discount)->toBe('20.00')
        ->and($bundle->bundle_version)->toBe($version + 1)->and(choiceComposition('FAN')[1]['choice'])->toBe('any');
    // And a row that changes nothing leaves the version.
    choiceImport([['FAN', '', '', '', 'SCARF; SHIRT[*]', '20%']]);
    expect($bundle->refresh()->bundle_version)->toBe($version + 1);
});

it('reads an article with brackets that the file itself creates as an article, in the dry run too (BN-70)', function (bool $dry): void {
    choiceSet();
    $import = choiceImport([['SHIRT[NEW]', 'Товар со скобками', 'Посуда', '100', '', ''], ['BX', 'Набор X', 'Посуда', '', 'SCARF; SHIRT[NEW]', '10%']], $dry);

    expect([$import->created_count, $import->error_count])->toBe([2, 0]);

    if (! $dry) {
        expect(array_column(choiceComposition('BX'), 'sku'))->toBe(['SCARF', 'SHIRT[NEW]']);
    }
})->with([true, false]);

it('refuses the syntax with the choice off and keeps the meaning of old files (BN-56, BN-70)', function (): void {
    bundlesOn();
    sellable(['sku' => 'CUP [*]', 'name' => 'Чашка со звёздочкой']);
    sellable(['sku' => 'SPOON', 'name' => 'Ложка']);
    $card = variantCard(['sku' => 'SHIRT'], $size = optionWith('Размер', ['S']));
    variantOf($card, [$size->values[0]], ['sku' => 'SHIRT-S', 'stock_qty' => 3]);

    foreach ([true, false] as $dry) {
        $import = choiceImport([['SET', 'Набор', 'Посуда', '', 'CUP [*]×2; SPOON', '10%'], ['OFF', 'Набор', 'Посуда', '', 'SPOON; SHIRT[*]', '10%']], $dry);
        expect([$import->created_count, $import->error_count])->toBe([1, 1])
            ->and(ImportIssue::query()->where('import_id', $import->id)->sole()->message)->toBe(__('bundles.errors.choice_off'));
    }

    expect(array_column(choiceComposition('SET'), 'sku'))->toBe(['CUP [*]', 'SPOON']);
    $template = ImportFiles::tempPath('xlsx');
    app(ImportTemplateBuilder::class)->build($template);
    expect(ImportHarness::analyzed($template)->analysis['summary']['bundles'])->toBe(1);
});

it('exports choosable rows in the same syntax and reads the file back unchanged (BN-70)', function (bool $on): void {
    ['bundle' => $bundle, 'shirt' => $shirt, 'm' => $m, 'l' => $l] = choiceSet();
    $list = makeChoiceBundle([['unit' => 'c:'.$shirt->id, 'qty' => 2, 'choice' => 'list', 'variants' => [$l->id, $m->id]]], ['sku' => 'LIST', 'name' => 'По списку']);
    $path = ImportFiles::tempPath('xlsx');
    $on || bundlesOn(['bundle_choice_enabled' => false]);
    app(CatalogExporter::class)->export([], $path);
    $file = (string) json_encode(SimpleExcelReader::create($path)->getRows()->all(), JSON_UNESCAPED_UNICODE);

    expect($file)->toContain('SHIRT[*]×1', 'SHIRT[SHIRT-L|SHIRT-M]×2');

    choiceOn();
    $versions = [$bundle->refresh()->bundle_version, $list->refresh()->bundle_version];
    $import = ImportHarness::run(ImportHarness::analyzed($path));
    expect($import->error_count)->toBe(0)->and([$bundle->refresh()->bundle_version, $list->refresh()->bundle_version])->toBe($versions);
})->with([true, false]);

it('never puts a bundle with a choice into the feed and counts it apart (BN-71)', function (bool $exported): void {
    feedSettings();
    ['bundle' => $bundle, 'scarf' => $scarf] = choiceSet();
    $plain = makeBundle([[$scarf, 2]], attributes: ['name' => 'Два шарфа']);
    bundlesOn(['bundle_feed_enabled' => $exported]);

    $names = feedNames(builtFeed());
    $skipped = FeedBuild::query()->latest('id')->first()->skipped;

    expect($names)->not->toContain($bundle->name)->and($skipped['bundle_choice'])->toBe(1)
        ->and(in_array('Два шарфа', $names, true))->toBe($exported)
        ->and($skipped['bundle'] ?? 0)->toBe($exported ? 0 : 1);
})->with([true, false]);

it('offers a companion with a choice with «Выбрать» and counts its base variant (BN-72, NF-161)', function (): void {
    ['bundle' => $bundle, 'shirt' => $shirt, 'm' => $m] = choiceSet();
    DB::table('product_variants')->where('product_id', $shirt->id)->update(['cost_price' => '1000.00']);
    DB::table('products')->where('sku', 'SCARF')->update(['cost_price' => '600.00']);
    bundlesOn(['bundle_counts_as_discounted' => false]);
    discountsOn(DiscountFloor::Cost);
    togetherOn();
    $phone = sellable(['name' => 'Мяч', 'base_price' => '900.00']);
    $rule = togetherRule($phone, [$bundle], ['value' => '50.00']);
    $count = function (string $url): int {
        $this->get($url);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get($url)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $html = (string) $this->get('/product/'.$phone->slug)->assertOk()->getContent();
    expect($html)->toContain('data-together-offer="'.$bundle->id.'"', 'data-action="together-select"')->not->toContain('data-action="together"')
        // The floor «purchase price» of the base variant: 2 700 − (600 + 1 000) = 1 100 at most, so half (1 350) is cut.
        ->and($html)->toContain('1'."\u{202F}".'100');
    togetherOn(false);
    $without = $count('/product/'.$phone->slug);
    togetherOn();
    expect($count('/product/'.$phone->slug) - $without)->toBeLessThanOrEqual(4);

    $this->postJson('/cart/together', ['product_id' => $phone->id, 'companion_id' => $bundle->id])->assertStatus(422)
        ->assertJsonPath('message', __('discounts.together.needs_choice', ['name' => $bundle->name]));
    expect(app(CartPricing::class)->for($cart = cartWith($phone), app(CartService::class)->summary($cart))->togetherHints)->not->toBe([]);

    // Switched off with a cache that still says «fine»: not offered.
    bundlesOn(['bundle_choice_enabled' => false]);
    expect((string) $this->get('/product/'.$phone->slug)->getContent())->not->toContain('data-together-offer="'.$bundle->id.'"');
});

it('adds both with the choice made on the card of a main bundle (BN-72)', function (): void {
    ['bundle' => $bundle, 'shirt' => $shirt, 'm' => $m, 'l' => $l] = choiceSet();
    bundlesOn(['bundle_counts_as_discounted' => false]);
    discountsOn();
    togetherOn();
    $ball = sellable(['name' => 'Мяч', 'base_price' => '900.00']);
    togetherRule($bundle, [$ball]);

    expect((string) $this->get('/product/'.$bundle->slug)->getContent())->toContain('$store.bundleChoice.values', 'data-action="together"');

    $data = ['product_id' => $bundle->id, 'companion_id' => $ball->id];
    $this->postJson('/cart/together', $data)->assertStatus(422);
    $this->postJson('/cart/together', [...$data, 'choice' => [$shirt->id => $m->id]])->assertOk();
    $cart = Cart::query()->latest('id')->firstOrFail();
    $this->withCredentials()->withCookie('cart', $cart->token);
    expect($cart->items()->orderBy('id')->pluck('bundle_choice')->all())->toBe([$shirt->id.':'.$m->id, '']);

    // The same choice is «already there»; another one is a line of its own.
    $this->postJson('/cart/together', [...$data, 'choice' => [$shirt->id => $m->id]])->assertOk();
    $this->postJson('/cart/together', [...$data, 'choice' => [$shirt->id => $l->id]])->assertOk();
    expect(CartItem::query()->where('cart_id', $cart->id)->orderBy('id')->pluck('qty', 'bundle_choice')->all())
        ->toBe([$shirt->id.':'.$m->id => 1, '' => 3, $shirt->id.':'.$l->id => 1]);
});

it('shows a choosable bundle under «Выгоднее в комплекте» of its card (BN-63)', function (): void {
    ['bundle' => $bundle, 'shirt' => $shirt, 'm' => $m, 's' => $s] = choiceSet();
    bundlesOn(['bundle_show_on_parts' => true]);

    foreach ([$m, $s] as $variant) {
        $html = (string) $this->get('/product/'.$shirt->slug.'?variant='.$variant->id)->assertOk()->getContent();
        expect($html)->toContain('data-related="in-bundles"', $bundle->name);
    }

    bundlesOn(['bundle_choice_enabled' => false]);
    app(BundleAggregator::class)->refreshChoices();
    expect((string) $this->get('/product/'.$shirt->slug)->getContent())->not->toContain('data-related="in-bundles"');
});
