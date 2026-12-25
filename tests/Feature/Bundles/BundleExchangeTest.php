<?php

declare(strict_types=1);

use App\Enums\BulkPriceOperation;
use App\Enums\BundlePriceMode;
use App\Enums\ImportField;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Customer;
use App\Models\FeedBuild;
use App\Models\Import;
use App\Models\ImportIssue;
use App\Models\PriceHistory;
use App\Models\Product;
use App\Models\User;
use App\Services\Bundles\BundleBulkDiscount;
use App\Services\Export\CatalogExporter;
use App\Services\Export\CustomerOrdersExporter;
use App\Services\Export\ImportTemplateBuilder;
use App\Services\Export\OrdersExporter;
use App\Services\Import\ColumnMapper;
use App\Services\Orders\OrderService;
use App\Services\Pricing\BulkPriceChanger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ImportFiles;
use Tests\Support\ImportHarness;

beforeEach(function (): void {
    Storage::fake('local');
    Queue::fake();
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
    bundlesOn();
});

/** @param  list<list<string|int|float|null>>  $rows */
function importRows(array $rows, array $attributes = []): Import
{
    return ImportHarness::run(ImportHarness::analyzed(ImportFiles::csv($rows), $attributes));
}

function bundleHead(): array
{
    return ['Артикул', 'Название', 'Категория', 'Цена', 'Остаток', 'Состав комплекта', 'Скидка комплекта'];
}

function compositionOf(string $sku): array
{
    return Product::query()->where('sku', $sku)->sole()->bundleItems()->with('product')->get()
        ->map(fn ($row): array => [$row->product->sku, $row->qty])->all();
}

it('maps the bundle columns only while bundles are on (BN-52)', function (): void {
    foreach (['Состав комплекта', 'Комплект: состав', 'bundle'] as $header) {
        expect((new ColumnMapper)->autoMap([$header]))->toBe([0 => ImportField::Composition->value]);
    }

    expect((new ColumnMapper)->autoMap(['Скидка комплекта']))->toBe([0 => ImportField::BundleDiscount->value])
        ->and(ImportField::columns())->toContain(ImportField::Composition);

    bundlesOn(['bundles_enabled' => false]);

    expect((new ColumnMapper)->autoMap(['Состав комплекта']))->toBe([0 => null])
        ->and(ImportField::columns())->not->toContain(ImportField::Composition);
});

it('never reads a «Состав» or «Комплект» column as a composition, bundles on or off (BN-52)', function (bool $enabled): void {
    bundlesOn(['bundles_enabled' => $enabled]);

    expect((new ColumnMapper)->autoMap(['Состав', 'состав', 'Composition', 'Комплект', 'комплект']))->toBe([0 => null, 1 => null, 2 => null, 3 => null, 4 => null]);

    $import = importRows([
        ['Артикул', 'Название', 'Категория', 'Цена', 'Состав', 'Комплект'],
        ['BREAD', 'Хлеб', 'Выпечка', '80', 'мука, вода; соль', 'пакет; клипса'],
    ]);
    $bread = Product::query()->where('sku', 'BREAD')->sole();

    expect($bread->isBundle())->toBeFalse()
        ->and($import->created_count)->toBe(1)
        ->and($import->error_count)->toBe(0)
        ->and($import->warning_count)->toBe(0)
        ->and($import->mapping[4])->toBeNull()
        ->and($import->mapping[5])->toBeNull();
})->with([true, false]);

it('warns about a bundle discount without a composition on a new article (BN-52)', function (bool $dryRun): void {
    $import = importRows([
        bundleHead(),
        ['LONE', 'Одиночка', 'Посуда', '100', '', '', '10%'],
    ], ['dry_run' => $dryRun]);
    $issue = ImportIssue::query()->where('import_id', $import->id)->sole();

    expect($issue->message)->toBe(__('import.warnings.bundle_discount_ignored'))
        ->and($issue->row_number)->toBe(2)
        ->and($import->warning_count)->toBe(1)
        ->and($import->error_count)->toBe(0)
        ->and($import->created_count)->toBe(1)
        ->and(Product::query()->where('sku', 'LONE')->first()?->isBundle())->toBe($dryRun ? null : false);
})->with([true, false]);

it('creates bundles after their components further down the file and keeps a broken one out (BN-52)', function (): void {
    $import = importRows([
        bundleHead(),
        ['SET', 'Набор', 'Посуда', '', '7', 'CUP×2; SPOON', '10%'],
        ['FIX', 'Набор свой', 'Посуда', '500', '', 'CUP x3', ''],
        ['BAD', 'Плохой', 'Посуда', '', '', 'CUP; NOPE', '10%'],
        ['CUP', 'Кружка', 'Посуда', '300', '10', '', ''],
        ['SPOON', 'Ложка', 'Посуда', '100', '10', '', ''],
    ]);

    $set = Product::query()->where('sku', 'SET')->sole();
    $fixed = Product::query()->where('sku', 'FIX')->sole();

    expect($set->isBundle())->toBeTrue()
        ->and($set->bundle_price_mode)->toBe(BundlePriceMode::Percent)
        ->and((string) $set->final_price)->toBe('630.00')
        ->and($set->stock_qty)->toBe(5)
        ->and(compositionOf('SET'))->toBe([['CUP', 2], ['SPOON', 1]])
        ->and($fixed->bundle_price_mode)->toBe(BundlePriceMode::Fixed)
        ->and((string) $fixed->final_price)->toBe('500.00')
        ->and(Product::query()->where('sku', 'BAD')->exists())->toBeFalse()
        ->and($import->created_count)->toBe(4)
        ->and($import->error_count)->toBe(1)
        ->and($import->analysis['summary']['bundles'])->toBe(3)
        ->and(ImportIssue::query()->where('import_id', $import->id)->pluck('message')->implode(' '))
        ->toContain('NOPE', __('import.warnings.bundle_stock'));
});

it('replaces a composition, keeps the type and never changes a broken bundle (BN-52, BN-02)', function (): void {
    ['bundle' => $bundle, 'spoon' => $spoon] = coffeeSet();

    $import = importRows([
        bundleHead(),
        ['NABOR-KOFE', 'Набор новый', '', '', '', 'TURKA; SPOON×2', ''],
        ['SPOON', '', '', '', '', 'TURKA×2', ''],
    ]);

    expect(compositionOf('NABOR-KOFE'))->toBe([['TURKA', 1], ['SPOON', 2]])
        ->and($bundle->refresh()->name)->toBe('Набор новый')
        ->and($bundle->bundle_price_mode)->toBe(BundlePriceMode::Percent)
        ->and((string) $bundle->final_price)->toBe('1485.00')
        ->and($spoon->refresh()->isBundle())->toBeFalse()
        ->and($import->error_count)->toBe(1)
        ->and($import->updated_count)->toBe(1);

    $version = $bundle->bundle_version;
    importRows([bundleHead(), ['NABOR-KOFE', 'Не менять', '', '', '', 'TURKA; NOPE', '']]);

    expect($bundle->refresh()->name)->toBe('Набор новый')->and($bundle->bundle_version)->toBe($version);
});

it('checks compositions in a dry run without writing (IM-08, BN-52)', function (): void {
    $import = importRows([
        bundleHead(),
        ['SET', 'Набор', 'Посуда', '', '', 'CUP×2', '10%'],
        ['BAD', 'Плохой', 'Посуда', '', '', 'NOPE×2', '10%'],
        ['CUP', 'Кружка', 'Посуда', '300', '10', '', ''],
    ], ['dry_run' => true]);

    expect(Product::query()->count())->toBe(0)->and($import->created_count)->toBe(2)->and($import->error_count)->toBe(1);
});

it('exports bundles and reads the file back without changes (BN-52, EX-01)', function (): void {
    ['bundle' => $bundle, 'turka' => $turka] = coffeeSet();
    $fixed = makeBundle([[$turka->refresh(), 6]], BundlePriceMode::Fixed, null, ['sku' => 'SIX', 'base_price' => '7000.00', 'name' => 'Упаковка']);
    $path = ImportFiles::tempPath('xlsx');
    app(CatalogExporter::class)->export([], $path);
    $before = [$bundle->refresh()->bundle_version, (string) $bundle->final_price, (string) $fixed->refresh()->final_price, compositionOf('NABOR-KOFE'), compositionOf('SIX')];

    $import = ImportHarness::run(ImportHarness::analyzed($path));

    expect($import->error_count)->toBe(0)->and($import->warning_count)->toBe(0)
        ->and([$bundle->refresh()->bundle_version > 0, (string) $bundle->final_price, (string) $fixed->refresh()->final_price, compositionOf('NABOR-KOFE'), compositionOf('SIX')])
        ->toBe([true, $before[1], $before[2], $before[3], $before[4]])
        ->and($fixed->bundle_price_mode)->toBe(BundlePriceMode::Fixed)
        ->and($bundle->bundle_discount)->toBe('10.00');

    $template = ImportFiles::tempPath('xlsx');
    app(ImportTemplateBuilder::class)->build($template);

    expect(ImportHarness::analyzed($template)->analysis['summary']['bundles'])->toBe(1);
});

it('leaves bundles out of the feed unless asked, then publishes the live figure (BN-30)', function (): void {
    feedSettings();
    ['bundle' => $bundle, 'turka' => $turka] = coffeeSet();

    expect(feedNames(builtFeed()))->not->toContain('Набор для кофе')
        ->and(FeedBuild::query()->latest('id')->first()->skipped['bundle'])->toBe(1);

    bundlesOn(['bundle_feed_enabled' => true]);
    $offer = collect(feedOffers(builtFeed()))->first(fn ($offer): bool => (string) $offer->name === 'Набор для кофе');

    expect($offer)->not->toBeNull()->and((string) $offer['available'])->toBe('true')->and((string) $offer->price)->toBe('2475.00')
        ->and((string) $offer->barcode)->toBe('');

    $turka->update(['is_active' => false]);
    $offer = collect(feedOffers(builtFeed()))->first(fn ($offer): bool => (string) $offer->name === 'Набор для кофе');

    expect($offer === null || (string) $offer['available'] === 'false')->toBeTrue();
});

it('changes only the own price of fixed bundles in a bulk change (BN-51)', function (): void {
    ['bundle' => $bundle, 'turka' => $turka] = coffeeSet();
    $fixed = makeBundle([[$turka->refresh(), 2]], BundlePriceMode::Fixed, null, ['base_price' => '2000.00']);
    $admin = User::factory()->admin()->create();

    $result = app(BulkPriceChanger::class)->dispatch([$bundle->id, $fixed->id], BulkPriceOperation::IncreasePercent, '10', $admin);

    expect($result)->toBe(['products' => 1, 'jobs' => 1, 'bundles' => 1]);
});

it('sets the discount of the selected percent bundles with the bulk price right only (BN-51, NF-139)', function (): void {
    ['bundle' => $bundle, 'turka' => $turka, 'spoon' => $spoon] = coffeeSet();
    $fixed = makeBundle([[$turka->refresh(), 2]], BundlePriceMode::Fixed, null, ['base_price' => '2000.00']);
    $ids = [$bundle->id, $fixed->id, $spoon->id];
    $service = app(BundleBulkDiscount::class);

    expect(fn () => $service->apply($ids, '20', User::factory()->manager()->create()))->toThrow(AuthorizationException::class)
        ->and(fn () => $service->apply($ids, '100', User::factory()->admin()->create()))->toThrow(InvalidArgumentException::class);

    expect($service->apply($ids, '20', User::factory()->admin()->create()))->toBe(['changed' => 1, 'skipped' => 2])
        ->and((string) $bundle->refresh()->final_price)->toBe('2200.00')
        ->and((string) $fixed->refresh()->final_price)->toBe('2000.00')
        ->and(PriceHistory::query()->where('product_id', $bundle->id)->latest('id')->first()->source->value)->toBe('bundle');
});

it('writes the composition into the exports of orders only while bundles are on (BN-37, BN-45)', function (): void {
    ['bundle' => $bundle] = coffeeSet();
    $customer = Customer::factory()->create();
    $order = app(OrderService::class)->createFromCart(tap(Cart::factory()->create(), function ($cart) use ($bundle): void {
        CartItem::factory()->forProduct($bundle->refresh())->create(['cart_id' => $cart->id]);
    }), checkoutData());
    $order->forceFill(['customer_id' => $customer->id])->save();
    $cells = function (callable $write): string {
        $path = ImportFiles::tempPath('xlsx');
        $write($path);

        return json_encode(returnsXlsx($path), JSON_UNESCAPED_UNICODE);
    };
    $orders = fn (string $path) => app(OrdersExporter::class)->export([], $path);
    $history = fn (string $path) => app(CustomerOrdersExporter::class)->writeXlsx($customer, ['from' => '', 'until' => '', 'types' => [], 'statuses' => [], 'with_items' => true], $path);

    expect($cells($orders))->toContain('Состав комплекта', 'Турка × 1; Кофе 250 г × 2; Ложка × 1')
        ->and($cells($history))->toContain('Состав комплекта', 'Турка × 1; Кофе 250 г × 2; Ложка × 1');

    bundlesOn(['bundles_enabled' => false]);

    expect($cells($orders))->not->toContain('Состав комплекта')
        ->and($cells($history))->not->toContain('Состав комплекта');
});
