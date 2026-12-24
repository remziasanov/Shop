<?php

declare(strict_types=1);

use App\Enums\AdminTable;
use App\Enums\EmptyCellPolicy;
use App\Enums\StockDisplay;
use App\Filament\Pages\Settings\ManageWarehouseSettings;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Products\RelationManagers\VariantsRelationManager;
use App\Filament\Widgets\LowStockWidget;
use App\Jobs\SendMailNotification;
use App\Jobs\SendTelegramNotification;
use App\Mail\LowStockDigestMail;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Admin\TableViewPresets;
use App\Services\Catalog\ProductPresenter;
use App\Services\Export\CatalogExporter;
use App\Services\Export\ImportTemplateBuilder;
use App\Services\Import\ColumnMapper;
use App\Services\Import\ImportReader;
use App\Services\Orders\OrderService;
use App\Services\Stock\StockService;
use App\Services\Warehouse\LowStockDigest;
use App\Services\Warehouse\LowStockQuery;
use App\Services\Warehouse\LowStockThreshold;
use App\Settings\NotificationSettings;
use App\Settings\WarehouseSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\ImportFiles;
use Tests\Support\ImportHarness;

require_once __DIR__.'/../../Support/payments.php';

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'low_stock_threshold' => 3]);
    desk(['saved_views_enabled' => true]);
});

function lowOn(array $values = []): void
{
    warehouse(['low_stock_enabled' => true] + $values);
}

function lowAdmin(): User
{
    return User::factory()->admin()->create();
}

/** @return list<string> articles of the products the «Наличие» filter keeps */
function filtered(string $value): array
{
    $page = Livewire::test(ListProducts::class)->filterTable('stock', $value);

    return collect($page->instance()->getTableRecords()->items())->pluck('sku')->sort()->values()->all();
}

// ------------------------------------------------------------------ LS-01

it('is off after an update: no fields, no widget, no digest, the old filter even with thresholds filled (LS-01)', function (): void {
    $this->actingAs(lowAdmin());
    $low = sellable(['sku' => 'LOW', 'stock_qty' => 2]);
    $own = sellable(['sku' => 'OWN', 'stock_qty' => 8, 'low_stock_threshold' => 10]);
    Mail::fake();
    Queue::fake();

    Livewire::test(EditProduct::class, ['record' => $own->getRouteKey()])->assertFormFieldIsHidden('low_stock_threshold')
        ->call('save')->assertHasNoFormErrors();
    expect($own->fresh()->low_stock_threshold)->toBe(10)
        ->and(LowStockWidget::canView())->toBeFalse()
        ->and(filtered('low'))->toBe(['LOW'])
        ->and(app(TableViewPresets::class)->visible(AdminTable::Products))->toHaveKey('low_stock')->not->toHaveKey('reorder');

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->artisan('shop:low-stock')->assertSuccessful();
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    expect(array_filter($queries, fn (string $sql): bool => (bool) preg_match('/products|product_variants|stock_movements/', $sql)))->toBe([]);
    Queue::assertNothingPushed();
});

// ------------------------------------------------------------------ LS-02, LS-03, LS-05

it('takes the own threshold, then the card’s, then the shop’s; 0 is not watched (LS-02, LS-03)', function (): void {
    lowOn();
    $color = optionWith('Цвет', ['Красный', 'Синий', 'Белый']);
    $card = variantCard(['low_stock_threshold' => 5], $color);
    $inherits = variantOf($card, [$color->values[0]], ['stock_qty' => 4]);
    $own = variantOf($card, [$color->values[1]], ['stock_qty' => 4, 'low_stock_threshold' => 1]);
    $off = variantOf($card, [$color->values[2]], ['stock_qty' => 0, 'low_stock_threshold' => 0]);
    $threshold = app(LowStockThreshold::class);

    expect($threshold->resolve($inherits))->toBe([5, 'card'])->and($threshold->resolve($own))->toBe([1, 'own'])
        ->and($threshold->resolve($off))->toBe([0, 'own'])->and($threshold->resolve(sellable()))->toBe([3, 'shop']);
});

it('filters by the thresholds: «Мало», «Мало и закончились», cards by their active variants (LS-03, LS-05)', function (): void {
    lowOn();
    $this->actingAs(lowAdmin());
    sellable(['sku' => 'SHOP', 'stock_qty' => 3]);
    sellable(['sku' => 'OWN', 'stock_qty' => 8, 'low_stock_threshold' => 10]);
    sellable(['sku' => 'NOT', 'stock_qty' => 2, 'low_stock_threshold' => 1]);
    sellable(['sku' => 'ZERO', 'stock_qty' => 0]);
    sellable(['sku' => 'IGNORED', 'stock_qty' => 1, 'low_stock_threshold' => 0]);
    sellable(['sku' => 'RESERVED', 'stock_qty' => 9, 'reserved_qty' => 8]);
    $color = optionWith('Цвет', ['Красный', 'Синий']);
    $card = variantCard(['sku' => 'CARD', 'low_stock_threshold' => 7], $color);
    variantOf($card, [$color->values[0]], ['stock_qty' => 6]);
    $hidden = variantCard(['sku' => 'HIDDEN'], optionWith('Размер', ['S']));
    variantOf($hidden, [$hidden->options()->first()->values()->first()], ['stock_qty' => 1, 'is_active' => false]);

    expect(filtered('low'))->toBe(['CARD', 'OWN', 'RESERVED', 'SHOP'])
        ->and(filtered('reorder'))->toBe(['CARD', 'OWN', 'RESERVED', 'SHOP', 'ZERO'])
        ->and(app(TableViewPresets::class)->visible(AdminTable::Products))->toHaveKey('reorder');
});

it('offers «Мало» with the thresholds even without saved views (LS-05)', function (): void {
    desk(['saved_views_enabled' => false]);
    lowOn();
    $this->actingAs(lowAdmin());
    sellable(['sku' => 'LOW', 'stock_qty' => 2]);
    sellable(['sku' => 'FULL', 'stock_qty' => 20]);

    expect(filtered('low'))->toBe(['LOW']);
    Livewire::test(ListProducts::class)->assertTableColumnExists('low_stock_threshold');
});

it('saves the threshold of a product and of variants, in the form and in bulk (LS-02)', function (): void {
    lowOn();
    $this->actingAs(lowAdmin());
    $product = sellable();
    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])->fillForm(['low_stock_threshold' => 12])->call('save')->assertHasNoFormErrors();
    expect($product->fresh()->low_stock_threshold)->toBe(12);

    $color = optionWith('Цвет', ['Красный', 'Синий']);
    $card = variantCard([], $color);
    $red = variantOf($card, [$color->values[0]]);
    $blue = variantOf($card, [$color->values[1]]);
    $table = Livewire::test(VariantsRelationManager::class, ['ownerRecord' => $card->fresh(), 'pageClass' => EditProduct::class]);
    $table->callTableBulkAction('set_threshold', [$red, $blue], ['low_stock_threshold' => 0]);
    expect([$red->fresh()->low_stock_threshold, $blue->fresh()->low_stock_threshold])->toBe([0, 0]);
    $table->call('updateTableColumnState', 'low_stock_threshold', (string) $red->id, '4');
    expect($red->fresh()->low_stock_threshold)->toBe(4)->and($red->fresh()->stock_qty)->toBe($red->stock_qty);
});

// ------------------------------------------------------------------ LS-04

it('keeps the storefront label on the shop threshold unless the separate switch is on (LS-04)', function (): void {
    sales(['stock_display' => StockDisplay::Low]);
    $few = sellable(['stock_qty' => 5, 'low_stock_threshold' => 8]);
    $never = sellable(['stock_qty' => 1, 'low_stock_threshold' => 0]);
    $label = fn (Product $product): string => app(ProductPresenter::class)->present($product->fresh())->availability['state'];

    expect([$label($few), $label($never)])->toBe(['in', 'low']);
    lowOn();
    expect([$label($few), $label($never)])->toBe(['in', 'low']);
    warehouse(['low_stock_storefront' => true]);
    expect([$label($few), $label($never)])->toBe(['low', 'in']);
});

// ------------------------------------------------------------------ LS-06

function digestSettings(array $values = []): void
{
    lowOn($values + ['low_stock_digest_mail' => true, 'low_stock_hour' => 9, 'low_stock_recipients' => ['stock@example.com']]);
}

it('sends the digest once a day, not before the hour and only on the chosen days (LS-06)', function (): void {
    Queue::fake();
    digestSettings(['low_stock_weekdays' => [4]]); // Thursday
    sellable(['stock_qty' => 1]);

    $this->travelTo('2026-12-24 08:12:00');
    $this->artisan('shop:low-stock')->assertSuccessful();
    Queue::assertNothingPushed();

    $this->travelTo('2026-12-24 11:12:00'); // the 09:00 run was missed
    $this->artisan('shop:low-stock');
    $this->artisan('shop:low-stock');
    Queue::assertPushed(SendMailNotification::class, 1);
    expect(app(WarehouseSettings::class)->low_stock_digest_sent_on)->toBe('2026-12-24');

    $this->travelTo('2026-12-25 12:12:00'); // Friday is not chosen
    $this->artisan('shop:low-stock');
    Queue::assertPushed(SendMailNotification::class, 1);
});

it('uses each channel by its own switch; the addresses default to the order ones (LS-06)', function (): void {
    Queue::fake();
    $mail = app(NotificationSettings::class);
    $mail->notify_emails = ['one@example.com', 'two@example.com'];
    $mail->save();
    connectTelegramBot(['enabled' => true, 'work_chat_id' => '-1001']);
    sellable(['stock_qty' => 1]);
    $this->travelTo('2026-12-24 10:12:00');

    digestSettings(['low_stock_recipients' => [], 'low_stock_digest_telegram' => true]);
    $this->artisan('shop:low-stock');
    Queue::assertPushed(SendMailNotification::class, 2);
    Queue::assertPushed(SendTelegramNotification::class, 1);

    warehouse(['low_stock_digest_mail' => false]);
    $this->travel(1)->days();
    $this->artisan('shop:low-stock');
    Queue::assertPushed(SendMailNotification::class, 2);
    Queue::assertPushed(SendTelegramNotification::class, 2);
});

it('does not send an empty digest (LS-06)', function (): void {
    Queue::fake();
    digestSettings();
    sellable(['stock_qty' => 50]);
    $this->travelTo('2026-12-24 10:12:00');

    $this->artisan('shop:low-stock');
    Queue::assertNothingPushed();

    warehouse(['low_stock_skip_empty' => false, 'low_stock_digest_sent_on' => null]);
    $this->artisan('shop:low-stock');
    Queue::assertPushed(SendMailNotification::class, 1);
});

it('lists what ran out in the last day and what is low, without purchase prices (LS-06)', function (): void {
    lowOn();
    $sold = sellable(['sku' => 'SOLD', 'stock_qty' => 1, 'cost_price' => '777.00']);
    sellable(['sku' => 'LONG-GONE', 'stock_qty' => 0]);
    sellable(['sku' => 'LOW', 'name' => '<b>Кружка</b>', 'stock_qty' => 2]);
    sellable(['sku' => 'FULL', 'stock_qty' => 30]);
    app(OrderService::class)->createFromCart(cartWith($sold), checkoutData());

    $digest = app(LowStockDigest::class)->build();

    expect([$digest['out_count'], $digest['low_count']])->toBe([1, 1])
        ->and(array_column($digest['out'], 'sku'))->toBe(['SOLD'])
        ->and(array_column($digest['low'], 'sku'))->toBe(['LOW'])
        ->and($digest['url'])->toContain('reorder');
    $html = app(LowStockDigest::class)->telegramHtml($digest);
    expect($html)->toContain('&lt;b&gt;Кружка', 'SOLD')->not->toContain('<b>Кружка', '777', 'Иван');

    $mail = (new LowStockDigestMail($digest))->render();
    expect($mail)->toContain('SOLD', 'LOW')->not->toContain('<b>Кружка', '777');

    $this->travel(25)->hours();
    expect(app(LowStockDigest::class)->build()['out_count'])->toBe(0);
});

it('shows at most 30 lines and stays within one Telegram message (LS-06)', function (): void {
    lowOn();
    foreach (range(1, 40) as $i) {
        sellable(['sku' => 'S'.str_pad((string) $i, 3, '0', STR_PAD_LEFT), 'name' => str_repeat('Очень длинное название ', 10), 'stock_qty' => 1]);
    }

    $digest = app(LowStockDigest::class)->build();
    $html = app(LowStockDigest::class)->telegramHtml($digest);

    expect($digest['low'])->toHaveCount(30)->and($digest['low_count'])->toBe(40)
        ->and(mb_strlen($html))->toBeLessThanOrEqual(4096)->and($html)->toContain('и ещё');
});

it('sends figures only when the time budget is spent (LS-06, NF-108)', function (): void {
    lowOn();
    sellable(['stock_qty' => 1]);

    $digest = app(LowStockDigest::class)->build(microtime(true) - 1);

    expect($digest['low_count'])->toBe(1)->and($digest['low'])->toBe([])->and($digest['out'])->toBe([]);
});

it('mails the digest to the address of the job', function (): void {
    lowOn();
    sellable(['stock_qty' => 1]);
    Mail::fake();

    (new SendMailNotification(0, SendMailNotification::LOW_STOCK, 'stock@example.com', '2026-12-24', app(LowStockDigest::class)->build()))->handle();

    Mail::assertSent(LowStockDigestMail::class, fn (LowStockDigestMail $mail): bool => $mail->hasTo('stock@example.com'));
});

// ------------------------------------------------------------------ LS-07

it('adds «Порог остатка» to the template and the export only while on, and always reads it (LS-07)', function (): void {
    $product = sellable(['sku' => 'THR-1', 'low_stock_threshold' => 7]);
    $reader = new ImportReader;
    $files = function () use ($reader, $product): array {
        $template = ImportFiles::tempPath('xlsx');
        app(ImportTemplateBuilder::class)->build($template);
        $export = ImportFiles::tempPath('xlsx');
        app(CatalogExporter::class)->export(['product_ids' => [$product->id]], $export);
        $rows = array_values(iterator_to_array($reader->open($export, 'Товары')));

        return [$reader->headers($template, 'Товары'), $rows];
    };

    [$template, $rows] = $files();
    expect($template)->not->toContain('Порог остатка')->and($rows[0])->not->toContain('Порог остатка');

    lowOn();
    [$template, $rows] = $files();
    $column = array_search('Порог остатка', $rows[0], true);
    expect($template)->toContain('Порог остатка')->and($rows[1][$column])->toBe('7');

    warehouse(['low_stock_enabled' => false]);
    expect((new ColumnMapper)->autoMap(['Порог остатка', 'reorder point']))->toBe([0 => 'low_stock', 1 => null]);
});

it('imports the threshold: create, change, empty cell by the policy (LS-07)', function (): void {
    $keep = sellable(['sku' => 'KEEP', 'low_stock_threshold' => 4]);
    $change = sellable(['sku' => 'CHANGE', 'low_stock_threshold' => 4]);
    $run = fn (array $rows, array $options): mixed => ImportHarness::run(ImportHarness::analyzed(ImportFiles::csv($rows), $options));

    $run([['Артикул', 'Название', 'Категория', 'Цена', 'Порог остатка'], ['NEW', 'Новый', 'Разное', '10', '6'], ['CHANGE', '', '', '10', '0'], ['KEEP', '', '', '10', '']], []);

    expect(Product::query()->where('sku', 'NEW')->value('low_stock_threshold'))->toBe(6)
        ->and($change->fresh()->low_stock_threshold)->toBe(0)->and($keep->fresh()->low_stock_threshold)->toBe(4);

    $run([['Артикул', 'Название', 'Категория', 'Цена', 'Порог остатка'], ['KEEP', 'x', 'Разное', '10', '']], ['options' => ['empty_cell_policy' => EmptyCellPolicy::Clear->value]]);
    expect($keep->fresh()->low_stock_threshold)->toBeNull();
});

// ------------------------------------------------------------------ LS-08

it('shows the widget with two queries, cached for ten minutes, and none while off (LS-08)', function (): void {
    $this->actingAs(lowAdmin());
    lowOn();
    sellable(['sku' => 'LOW', 'stock_qty' => 2]);
    sellable(['sku' => 'OUT', 'stock_qty' => 0]);
    $widget = new LowStockWidget;

    DB::flushQueryLog();
    DB::enableQueryLog();
    $summary = $widget->summary();
    $first = count(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => str_contains($sql, 'product')));
    $widget->summary();
    $second = count(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => str_contains($sql, 'product')));
    DB::disableQueryLog();

    expect([$summary['low'], $summary['out']])->toBe([1, 1])->and(array_column($summary['items'], 'sku'))->toBe(['OUT', 'LOW'])
        ->and($first)->toBe(2)->and($second)->toBe(2);
    Livewire::test(LowStockWidget::class)->assertSee('LOW')->assertSee('Мало на складе');

    warehouse(['low_stock_enabled' => false]);
    expect(LowStockWidget::canView())->toBeFalse();
    $this->actingAs(staffWith(['dashboard.view']));
    lowOn();
    expect(LowStockWidget::canView())->toBeFalse();
});

// ------------------------------------------------------------------ settings

it('saves the low stock settings tab and checks the addresses (LS-01, LS-06)', function (): void {
    $this->actingAs(lowAdmin());

    Livewire::test(ManageWarehouseSettings::class)
        ->fillForm(['low_stock_enabled' => true, 'low_stock_recipients' => ['nope']])->call('save')->assertHasFormErrors(['low_stock_recipients.0']);
    Livewire::test(ManageWarehouseSettings::class)
        ->fillForm(['low_stock_enabled' => true, 'low_stock_digest_mail' => true, 'low_stock_hour' => 7, 'low_stock_weekdays' => ['5', '1'], 'low_stock_recipients' => ['a@example.com']])
        ->call('save')->assertHasNoFormErrors();
    app()->forgetInstance(WarehouseSettings::class);
    $settings = app(WarehouseSettings::class);

    expect([$settings->low_stock_enabled, $settings->low_stock_digest_mail, $settings->low_stock_hour, $settings->low_stock_weekdays, $settings->low_stock_recipients])
        ->toBe([true, true, 7, [1, 5], ['a@example.com']]);
});

it('finds the units for the queries with a variant of the card’s threshold', function (): void {
    lowOn();
    $color = optionWith('Цвет', ['Красный']);
    $card = variantCard(['low_stock_threshold' => 9], $color);
    variantOf($card, [$color->values[0]], ['stock_qty' => 5]);

    $unit = app(LowStockQuery::class)->units()->first();

    expect([(int) $unit->available, (int) $unit->threshold])->toBe([5, 9]);
    app(StockService::class)->setStock($card->variants()->first(), 0);
    expect(app(LowStockQuery::class)->counts())->toBe(['low' => 0, 'out' => 1]);
});

it('does not take a row of a removed variant for a movement of the card (LS-06)', function (): void {
    lowOn();
    $product = sellable(['sku' => 'CARD-NOW-PLAIN', 'stock_qty' => 0]);
    StockMovement::factory()->create(['product_id' => $product->id, 'variant_id' => null, 'is_variant_row' => true, 'stock_delta' => -1]);

    expect(app(LowStockDigest::class)->build()['out_count'])->toBe(0);
});
