<?php

declare(strict_types=1);

use App\Enums\ImportField;
use App\Enums\MeasureSource;
use App\Filament\Resources\Categories\Pages\EditCategory;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Jobs\SetProductMeasures;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Delivery\ItemMeasures;
use App\Services\Delivery\Measure;
use App\Services\Delivery\MeasureWriter;
use App\Services\Delivery\OrderWeight;
use App\Services\Delivery\ParcelEstimator;
use App\Services\Export\CatalogExporter;
use App\Services\Import\ColumnMapper;
use App\Services\Orders\OrderService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\SimpleExcel\SimpleExcelReader;
use Tests\Support\ImportFiles;
use Tests\Support\ImportHarness;

/*
 * WD-01…WD-10: weight and dimensions.
 */

beforeEach(function (): void {
    $this->withoutVite();
    Storage::fake('local');
});

function measuredShop(): void
{
    deliverySettings(['dimensions_enabled' => true]);
}

it('converts units without float at the bounds (WD-02, WD-10)', function (): void {
    expect(Measure::gramsFromKg('0,001'))->toBe(1)
        ->and(Measure::gramsFromKg('999.999'))->toBe(999_999)
        ->and(Measure::gramsFromKg('1000'))->toBe(1_000_000)
        ->and(Measure::gramsFromKg('1.500'))->toBe(1500)
        ->and(Measure::gramsFromKg('0,25'))->toBe(250)
        ->and(Measure::mmFromCm('30,5'))->toBe(305)
        ->and(Measure::kgFromGrams(1))->toBe('0.001')
        ->and(Measure::kgFromGrams(5200))->toBe('5.2')
        ->and(Measure::formatWeight(250))->toBe('250 г')
        ->and(Measure::formatWeight(1400))->toBe('1,4 кг');

    foreach (['0', '-1', '1000.001', '1,0001', 'пять', ''] as $value) {
        expect(fn () => Measure::gramsFromKg($value))->toThrow(InvalidArgumentException::class);
    }

    expect(fn () => Measure::mmFromCm('500.1'))->toThrow(InvalidArgumentException::class);
});

it('inherits weight and the three sides separately, up to two levels of categories (WD-03)', function (): void {
    measuredShop();
    $root = Category::factory()->create(['name' => 'Одежда', 'default_weight_g' => 250, 'default_length_mm' => 300, 'default_width_mm' => 200, 'default_height_mm' => 30]);
    $middle = Category::factory()->create(['parent_id' => $root->id]);
    $leaf = Category::factory()->create(['parent_id' => $middle->id]);
    $product = Product::factory()->inCategory($leaf)->create();
    $measures = fn (?ProductVariant $variant = null) => app(ItemMeasures::class)->for($product->fresh(), $variant);

    expect($measures()->weightG)->toBe(250)->and($measures()->weightSource)->toBe(MeasureSource::Category)
        ->and($measures()->weightCategory)->toBe('Одежда')->and($measures()->heightMm)->toBe(30)->and($measures()->isEstimate())->toBeTrue();

    $product->update(['weight_g' => 900]);
    expect($measures()->weightG)->toBe(900)->and($measures()->dimensionsSource)->toBe(MeasureSource::Category);

    $product->update(['length_mm' => 100, 'width_mm' => 90, 'height_mm' => 80]);
    expect($measures()->isEstimate())->toBeFalse()->and($measures()->lengthMm)->toBe(100);

    $variant = ProductVariant::factory()->create(['product_id' => $product->id, 'weight_g' => 1000]);
    expect($measures($variant)->weightG)->toBe(1000)->and($measures($variant)->weightSource)->toBe(MeasureSource::Variant)
        ->and($measures($variant)->lengthMm)->toBe(100);

    // A partial set of sides does not count.
    $lonely = Product::factory()->inCategory(Category::factory()->create())->create(['length_mm' => 100]);
    expect(app(ItemMeasures::class)->for($lonely)->dimensionsSource)->toBe(MeasureSource::Settings)
        ->and(app(ItemMeasures::class)->for($lonely)->weightG)->toBe(500);
});

it('estimates a parcel as a stack with the packaging (WD-04)', function (): void {
    measuredShop();
    deliverySettings(['package_weight_g' => 100]);
    $a = sellable(['weight_g' => 300, 'length_mm' => 100, 'width_mm' => 200, 'height_mm' => 50]);
    $b = sellable(['weight_g' => 500, 'length_mm' => 40, 'width_mm' => 300, 'height_mm' => 20]);

    $parcel = app(ParcelEstimator::class)->estimate([['product' => $a, 'variant' => null, 'qty' => 2], ['product' => $b, 'variant' => null, 'qty' => 1]]);

    // Sides sorted: a = 200×100×50, b = 300×40×20; height = 50·2 + 20.
    expect($parcel->weightG)->toBe(1200)->and([$parcel->lengthMm, $parcel->widthMm, $parcel->heightMm])->toBe([300, 120, 100])
        ->and($parcel->estimated)->toBeFalse()
        ->and(app(ParcelEstimator::class)->estimate([['product' => sellable(), 'variant' => null, 'qty' => 1]])->estimated)->toBeTrue();
});

it('loads no query per cart row for the weight of 20 rows (NF-129)', function (): void {
    measuredShop();
    $category = Category::factory()->create(['default_weight_g' => 100]);
    $lines = Product::factory()->inCategory($category)->count(20)->create()->map(fn (Product $p): array => ['product' => $p, 'variant' => null, 'qty' => 1])->all();
    app(ParcelEstimator::class)->estimate(array_slice($lines, 0, 1));

    DB::enableQueryLog();
    DB::flushQueryLog();
    app(ParcelEstimator::class)->estimate($lines);

    expect(DB::getQueryLog())->toBe([]);
});

it('keeps a snapshot in the order that later edits do not change (WD-05)', function (): void {
    measuredShop();
    sales(['min_order_amount' => 0]);
    $product = sellable(['weight_g' => 5200]);
    $order = app(OrderService::class)->createFromCart(cartWith($product), checkoutData());

    expect($order->items->first()->weight_g)->toBe(5200)->and($order->items->first()->length_mm)->toBe(200);

    $product->update(['weight_g' => 6000]);
    $weight = app(OrderWeight::class)->of($order->fresh());
    expect($weight['parcel']->weightG)->toBe(5200)->and($weight['current'])->toBeFalse();
});

it('writes no snapshot while off and counts such an order by the current data (WD-01, WD-05)', function (): void {
    sales(['min_order_amount' => 0]);
    $product = sellable(['weight_g' => 700]);
    $order = app(OrderService::class)->createFromCart(cartWith($product), checkoutData());

    expect($order->items->first()->weight_g)->toBeNull();

    measuredShop();
    $weight = app(OrderWeight::class)->of($order->fresh());
    expect($weight['parcel']->weightG)->toBe(700)->and($weight['current'])->toBeTrue();
});

it('imports every column, erases with «нет» and reports the rows that are wrong (WD-06)', function (): void {
    measuredShop();
    Queue::fake();
    $products = [
        'A' => sellable(['sku' => 'A', 'weight_g' => 100]),
        'B' => sellable(['sku' => 'B', 'weight_g' => 100, 'length_mm' => 10, 'width_mm' => 10, 'height_mm' => 10]),
        'C' => sellable(['sku' => 'C']),
    ];
    foreach (['D', 'E', 'F', 'G'] as $sku) {
        sellable(['sku' => $sku, 'weight_g' => 100]);
    }

    $import = ImportHarness::run(ImportHarness::analyzed(ImportFiles::csv([
        ['Артикул', 'Вес', 'Длина', 'Ширина', 'Высота', 'Габариты'],
        ['A', '0,25', '30', '20', '5', ''],
        ['B', 'нет', '-', '-', '-', ''],
        ['C', '250 г', '', '', '', '30x20х5,5'],
        ['D', '-1', '', '', '', ''],
        ['E', '1001', '', '', '', ''],
        ['F', '', '10', '10', '', ''],
        ['G', '', '10', '10', '10', '20x20x20'],
    ])));

    $a = $products['A']->fresh();
    expect([$a->weight_g, $a->length_mm, $a->width_mm, $a->height_mm])->toBe([250, 300, 200, 50])
        ->and([$products['B']->fresh()->weight_g, $products['B']->fresh()->length_mm])->toBe([null, null])
        ->and([$products['C']->fresh()->weight_g, $products['C']->fresh()->height_mm])->toBe([250, 55])
        ->and(Product::query()->whereIn('sku', ['D', 'E', 'F', 'G'])->whereNull('length_mm')->where('weight_g', 100)->count())->toBe(4)
        ->and($import->error_count)->toBe(4);
});

it('maps every synonym of appendix A while on (WD-06)', function (): void {
    measuredShop();
    $synonyms = [
        'weight' => ['Вес', 'вес кг', 'масса', 'weight'],
        'length' => ['Длина', 'length'],
        'width' => ['Ширина', 'width'],
        'height' => ['Высота', 'height'],
        'dimensions' => ['Габариты', 'размеры упаковки', 'ДхШхВ', 'dimensions'],
    ];

    foreach ($synonyms as $field => $headers) {
        foreach ($headers as $header) {
            expect((new ColumnMapper)->autoMap([$header]))->toBe([0 => $field], $header);
        }
    }
});

it('treats the columns as not used while off (WD-06)', function (): void {
    expect((new ColumnMapper)->autoMap(['Артикул', 'Вес', 'Габариты']))->toBe([0 => 'sku', 1 => null, 2 => null])
        ->and(ImportField::options())->not->toHaveKey('weight')
        ->and(array_map(fn (ImportField $f) => $f->value, ImportField::columns()))->not->toContain('weight', 'length');

    measuredShop();
    expect((new ColumnMapper)->autoMap(['Артикул', 'масса', 'ДхШхВ']))->toBe([0 => 'sku', 1 => 'weight', 2 => 'dimensions'])
        ->and(ImportField::options())->toHaveKey('weight')
        ->and(array_map(fn (ImportField $f) => $f->value, ImportField::columns()))->toContain('weight', 'length')->not->toContain('dimensions');
});

it('exports the own values only, so a re-import changes nothing (WD-07)', function (): void {
    $product = sellable(['sku' => 'A', 'weight_g' => 250, 'length_mm' => 300, 'width_mm' => 200, 'height_mm' => 55]);
    $plain = sellable(['sku' => 'B']);
    $plain->category->update(['default_weight_g' => 900]);
    $export = function (): array {
        $path = ImportFiles::tempPath('xlsx');
        app(CatalogExporter::class)->export([], $path);

        return SimpleExcelReader::create($path)->getRows()->keyBy('Артикул')->all();
    };

    expect(array_keys($export()['A']))->not->toContain('Вес', 'Длина');

    measuredShop();
    $rows = $export();
    expect($rows['A']['Вес'])->toEqual(0.25)->and($rows['A']['Высота'])->toEqual(5.5)->and($rows['B']['Вес'])->toBe('');

    Queue::fake();
    $path = ImportFiles::tempPath('xlsx');
    app(CatalogExporter::class)->export([], $path);
    ImportHarness::run(ImportHarness::analyzed($path));

    expect([$product->fresh()->weight_g, $product->fresh()->height_mm])->toBe([250, 55])->and($plain->fresh()->weight_g)->toBeNull();
});

it('shows the fields of the product and category forms only while on (WD-01, WD-08)', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    $product = sellable();

    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])->assertFormFieldIsHidden('weight_g');
    Livewire::test(EditCategory::class, ['record' => $product->category->getRouteKey()])->assertFormFieldIsHidden('default_weight_g');

    measuredShop();
    $product->category->update(['name' => 'Футболки', 'default_weight_g' => 250]);

    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->assertFormFieldIsVisible('weight_g')
        ->assertSee('Сейчас используется: 250 г (из категории „Футболки“)')
        ->fillForm(['length_mm' => '30'])->call('save')->assertHasFormErrors(['width_mm', 'height_mm']);

    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->fillForm(['weight_g' => '5,2', 'length_mm' => '30', 'width_mm' => '15', 'height_mm' => '15'])
        ->call('save')->assertHasNoFormErrors();

    $product->refresh();
    expect([$product->weight_g, $product->length_mm, $product->height_mm])->toBe([5200, 300, 150]);

    Livewire::test(EditCategory::class, ['record' => $product->category->getRouteKey()])
        ->fillForm(['default_weight_g' => '0.3'])->call('save')->assertHasNoFormErrors();

    expect($product->category->fresh()->default_weight_g)->toBe(300);
});

it('sets weight and size for many products through the queue with the right only (WD-08)', function (): void {
    measuredShop();
    $products = [sellable(), sellable()];
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);

    Queue::fake();
    Livewire::test(ListProducts::class)
        ->callTableBulkAction('setMeasures', $products, ['weight_g' => '0,4'])
        ->assertHasNoTableBulkActionErrors();
    Queue::assertPushed(SetProductMeasures::class, 1);

    (new SetProductMeasures([$products[0]->id, $products[1]->id], ['weight_g' => 400], $admin->id))->handle(app(MeasureWriter::class));
    expect($products[1]->fresh()->weight_g)->toBe(400)->and($products[1]->fresh()->length_mm)->toBeNull();

    expect(fn () => app(MeasureWriter::class)->write([$products[0]->id], ['weight_g' => 1], staffWith(['products.view', 'products.update'])))->toThrow(AuthorizationException::class);
    expect($products[0]->fresh()->weight_g)->toBe(400);
});

it('shows the weight line in the order card only while on (WD-09)', function (): void {
    sales(['min_order_amount' => 0]);
    $order = app(OrderService::class)->createFromCart(cartWith(sellable(['weight_g' => 1400, 'length_mm' => 100, 'width_mm' => 100, 'height_mm' => 100])), checkoutData());
    $this->actingAs(User::factory()->admin()->create());
    $url = OrderResource::getUrl('view', ['record' => $order]);

    $this->get($url)->assertDontSee(__('delivery.order.weight'));

    measuredShop();
    $this->get($url)->assertSee(__('delivery.order.weight'))->assertSee('1,4 кг (по текущим данным)');
});

it('publishes own weight and size in the feed only while on (WD-07)', function (): void {
    feedSettings();
    $product = feedProduct('Лампа', ['weight_g' => 250, 'length_mm' => 300, 'width_mm' => 200, 'height_mm' => 55]);
    $offer = fn (): SimpleXMLElement => feedOffers(builtFeed())[(string) $product->id];

    expect(isset($offer()->weight))->toBeFalse()->and(isset($offer()->dimensions))->toBeFalse();

    measuredShop();
    expect((string) $offer()->weight)->toBe('0.25')->and((string) $offer()->dimensions)->toBe('30/20/5.5');
});
